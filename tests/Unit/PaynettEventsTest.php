<?php

namespace Tests\Unit;

use App\Http\Controllers\PaynettEventsController;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\Quote;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request as OutgoingRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class PaynettEventsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config([
            'app.key' => 'base64:'.base64_encode(str_repeat('a', 32)),
            'services.paynett_events.url' => 'https://planner.example.test',
            'database.default' => 'sqlite',
        ]);
        Http::preventStrayRequests();
    }

    public function testOnlyVerifiedKeysAreStoredAndCompanyResponsesKeepThemPrivate(): void
    {
        Schema::create('companies', function (Blueprint $table) {
            $table->id();
            $table->string('company_key');
            $table->timestamps();
            $table->softDeletes();
        });
        $migration = require database_path('migrations/2026_12_29_000000_add_paynett_events_api_key_to_companies.php');
        $migration->up();
        $company = Company::withoutEvents(function () {
            $company = new Company();
            $company->company_key = 'company-identity';
            $company->save();

            return $company;
        });
        $user = Mockery::mock(User::class);
        $user->shouldReceive('isAdmin')->andReturnTrue();
        $user->shouldReceive('company')->andReturn($company);
        Http::fake(fn (OutgoingRequest $request) => match (true) {
            $request->hasHeader('Authorization', 'Bearer other-company-key') => Http::response([], 403),
            $request->hasHeader('Authorization', 'Bearer valid-key')
                && $request->hasHeader('X-Invoice-Ninja-Company', 'company-identity')
                && str_ends_with($request->url(), '/events/connection-check') => Http::response(['connected' => true]),
            default => Http::response([], 401),
        });

        $controller = new PaynettEventsController();
        $settings = fn (?string $key) => Company::withoutEvents(
            fn () => $controller->updateSettings($this->requestFor($user, ['api_key' => $key]))
        );
        $this->assertSame(['configured' => true], $settings('valid-key')->getData(true));
        $this->assertNotEquals('valid-key', DB::table('companies')->value('paynett_events_api_key'));
        $this->assertSame('valid-key', $company->fresh()->paynett_events_api_key);
        $this->assertArrayNotHasKey('paynett_events_api_key', $company->fresh()->attributesToArray());
        $this->assertSame(['configured' => true], $controller->settings($this->requestFor($user))->getData(true));

        foreach (['invalid-key', 'other-company-key'] as $invalidKey) {
            try {
                $settings($invalidKey);
                $this->fail('The unverified key was accepted.');
            } catch (HttpException $exception) {
                $this->assertSame(422, $exception->getStatusCode());
                $this->assertSame('valid-key', $company->fresh()->paynett_events_api_key);
            }
        }

        $this->assertSame(['configured' => false], $settings(null)->getData(true));
        $this->assertNull($company->fresh()->paynett_events_api_key);
    }

    public function testInvoiceReadAndQuoteWriteUseTheCurrentCompanyKeyAndHashedId(): void
    {
        $company = new Company();
        $company->company_key = 'company-identity';
        $company->paynett_events_api_key = 'workspace-key';
        $invoice = (new Invoice())->forceFill(['id' => 53, 'company_id' => 8, 'is_deleted' => false]);
        $quote = (new Quote())->forceFill(['id' => 54, 'company_id' => 8, 'is_deleted' => false]);
        $user = Mockery::mock(User::class);
        $user->shouldReceive('company')->andReturn($company);
        $user->shouldReceive('companyId')->andReturn(8);
        $user->shouldReceive('can')->with('edit', $invoice)->andReturnFalse();
        $user->shouldReceive('can')->with('view', $invoice)->andReturnTrue();
        $user->shouldReceive('can')->with('edit', $quote)->andReturnTrue();
        $event = ['id' => '4278da59-56d7-4c22-90e2-f7ba8e6fb516', 'name' => 'Winter show', 'start_date' => '2026-12-29'];
        Http::fake(fn (OutgoingRequest $request) => Http::response($request->method() === 'GET'
            ? ['linked' => [$event], 'events' => [$event + ['available' => true]], 'has_more' => true]
            : ['linked' => []]));

        $controller = new PaynettEventsController();
        $response = $controller->invoice($this->requestFor($user, ['search' => 'Winter', 'page' => 2]), $invoice);
        $this->assertSame([$event], $response->getData(true)['linked']);
        $this->assertFalse($response->getData(true)['can_edit']);
        $this->assertSame([], $response->getData(true)['events']);
        $this->assertFalse($response->getData(true)['has_more']);
        $request = $this->requestFor($user, ['event_id' => null, 'expected_event_ids' => [$event['id']]]);
        $this->assertSame(['linked' => []], $controller->updateQuote($request, $quote)->getData(true));
        Http::assertSent(fn (OutgoingRequest $request) => $request->method() === 'GET'
            && str_ends_with($request->url(), "/events/invoices/{$invoice->hashed_id}")
            && $request->hasHeader('Authorization', 'Bearer workspace-key')
            && $request->hasHeader('X-Invoice-Ninja-Company', 'company-identity'));
        Http::assertSent(fn (OutgoingRequest $request) => $request->method() === 'PUT'
            && str_ends_with($request->url(), "/events/quotes/{$quote->hashed_id}")
            && $request->data() === ['event_id' => null, 'expected_event_ids' => [$event['id']]]);
    }

    public function testCrossCompanyDocumentsAreRejectedBeforeContactingPlanner(): void
    {
        $foreign = (new Invoice())->forceFill(['company_id' => 20]);
        $user = Mockery::mock(User::class);
        $user->shouldReceive('companyId')->andReturn(10);
        Http::fake();

        try {
            (new PaynettEventsController())->invoice($this->requestFor($user), $foreign);
            $this->fail('The foreign invoice was accepted.');
        } catch (HttpException $exception) {
            $this->assertSame(404, $exception->getStatusCode());
            Http::assertNothingSent();
        }
    }

    public function testAConnectionFailureDoesNotReportAnUnconfirmedChangeAsRejected(): void
    {
        $company = new Company();
        $company->company_key = 'company-identity';
        $company->paynett_events_api_key = 'workspace-key';
        $invoice = (new Invoice())->forceFill(['id' => 53, 'company_id' => 8, 'is_deleted' => false]);
        $user = Mockery::mock(User::class);
        $user->shouldReceive('company')->andReturn($company);
        $user->shouldReceive('companyId')->andReturn(8);
        $user->shouldReceive('can')->with('edit', $invoice)->andReturnTrue();
        Http::fake(fn () => Http::failedConnection());

        try {
            $request = $this->requestFor($user, ['event_id' => null, 'expected_event_ids' => []]);
            (new PaynettEventsController())->updateInvoice($request, $invoice);
            $this->fail('The unconfirmed change was reported as successful.');
        } catch (HttpException $exception) {
            $this->assertSame(502, $exception->getStatusCode());
            $this->assertStringContainsString('Refresh the event link', $exception->getMessage());
        }
    }

    public function testNonAdministratorsCannotChangeTheCompanyKey(): void
    {
        $user = Mockery::mock(User::class);
        $user->shouldReceive('isAdmin')->andReturnFalse();
        Http::fake();

        try {
            (new PaynettEventsController())->updateSettings($this->requestFor($user, ['api_key' => 'workspace-key']));
            $this->fail('The non-administrator changed the API key.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
            Http::assertNothingSent();
        }
    }

    private function requestFor(User $user, array $data = []): Request
    {
        $request = Request::create('/', 'POST', $data);
        $request->setUserResolver(fn () => $user);

        return $request;
    }
}

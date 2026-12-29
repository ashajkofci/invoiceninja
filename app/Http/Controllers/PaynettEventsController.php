<?php

namespace App\Http\Controllers;

use App\Models\Invoice;
use App\Models\Quote;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

class PaynettEventsController extends BaseController
{
    public function settings(Request $request): JsonResponse
    {
        abort_unless($request->user()->isAdmin(), 403);

        return response()->json(['configured' => filled($request->user()->company()->paynett_events_api_key)]);
    }

    public function updateSettings(Request $request): JsonResponse
    {
        abort_unless($request->user()->isAdmin(), 403);

        $key = $request->validate(['api_key' => ['present', 'nullable', 'string', 'max:255', 'regex:/\A[A-Za-z0-9_-]+\z/']])['api_key'];
        if ($key !== null) {
            $this->plannerRequest($key, 'GET', 'invoices/connection-check', []);
        }

        $company = $request->user()->company();
        $company->paynett_events_api_key = $key;
        $company->save();

        return response()->json(['configured' => $key !== null]);
    }

    public function invoice(Request $request, Invoice $invoice): JsonResponse
    {
        return $this->document($request, $invoice, 'invoices');
    }

    public function updateInvoice(Request $request, Invoice $invoice): JsonResponse
    {
        return $this->document($request, $invoice, 'invoices', true);
    }

    public function quote(Request $request, Quote $quote): JsonResponse
    {
        return $this->document($request, $quote, 'quotes');
    }

    public function updateQuote(Request $request, Quote $quote): JsonResponse
    {
        return $this->document($request, $quote, 'quotes', true);
    }

    private function document(Request $request, Invoice|Quote $document, string $type, bool $update = false): JsonResponse
    {
        $user = $request->user();
        abort_unless((int) $document->company_id === (int) $user->companyId(), 404);
        $canEdit = ! $document->is_deleted && $user->can('edit', $document);
        abort_unless($update ? $canEdit : ($canEdit || $user->can('view', $document)), 403);

        $key = $user->company()->paynett_events_api_key;
        if (! $key) {
            abort_if($update, 409, 'Connect Paynett Events in Company Details first.');

            return response()->json(['configured' => false, 'linked' => [], 'events' => [], 'has_more' => false, 'can_edit' => false]);
        }

        $data = $update
            ? $request->validate(['event_id' => ['present', 'nullable', 'uuid']])
            : $request->validate(['search' => ['nullable', 'string', 'max:255'], 'page' => ['sometimes', 'integer', 'min:1', 'max:100000']]);
        $result = $this->plannerRequest($key, $update ? 'PUT' : 'GET', "{$type}/{$document->hashed_id}", $canEdit ? $data : []);

        $response = ['linked' => $result['linked']];
        if (! $update) {
            $response += [
                'configured' => true,
                'events' => $canEdit ? $result['events'] : [],
                'has_more' => $canEdit && $result['has_more'],
                'can_edit' => $canEdit,
            ];
        }

        return response()->json($response);
    }

    private function plannerRequest(#[\SensitiveParameter] string $key, string $method, string $path, array $data): array
    {
        $url = rtrim((string) config('services.paynett_events.url'), '/');
        abort_unless(filter_var($url, FILTER_VALIDATE_URL) && parse_url($url, PHP_URL_SCHEME) === 'https', 503, 'Set PAYNETT_EVENTS_URL to the HTTPS planner URL on the Invoice Ninja server.');

        try {
            $response = Http::acceptJson()->withToken($key)->withoutRedirecting()->connectTimeout(3)->timeout(15)
                ->send($method, "{$url}/api/invoice-ninja/events/{$path}", [$method === 'GET' ? 'query' : 'json' => $data]);
        } catch (ConnectionException) {
            abort(502, $method === 'PUT'
                ? 'Paynett Events did not confirm the change. Refresh the event link before trying again.'
                : 'Could not reach Paynett Events. Try again.');
        }

        match ($response->status()) {
            401, 403 => abort(422, 'Paynett Events rejected the company API key or the events module is unavailable.'),
            404 => abort(response()->json([
                'message' => $method === 'PUT'
                    ? 'Paynett Events could not find the selected event.'
                    : 'The Paynett Events integration endpoint is unavailable. Check the planner URL and deployment.',
            ], $method === 'PUT' ? 404 : 502)),
            409 => abort(409, 'This event already has a different document of this type. Refresh and choose another event.'),
            422 => abort(422, 'Paynett Events could not link this document. Check the workspace’s Invoice Ninja integration.'),
            default => null,
        };
        $result = $response->json();
        abort_unless(
            $response->successful() && is_array($result['linked'] ?? null)
                && ($method === 'PUT' || (is_array($result['events'] ?? null) && is_bool($result['has_more'] ?? null))),
            502,
            'Paynett Events returned an unexpected response.'
        );

        return $result;
    }
}

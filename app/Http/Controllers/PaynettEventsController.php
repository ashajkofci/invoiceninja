<?php

namespace App\Http\Controllers;

use App\Models\Company;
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
        $company = $request->user()->company();
        if ($key !== null) {
            $result = $this->plannerRequest($company, $key, 'GET', 'connection-check', []);
            abort_unless(($result['connected'] ?? false) === true, 502, 'Paynett Events returned an unexpected connection response.');
        }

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

        $company = $user->company();
        $key = $company->paynett_events_api_key;
        if (! $key) {
            abort_if($update, 409, 'Connect Paynett Events in Company Details first.');

            return response()->json(['configured' => false, 'linked' => [], 'events' => [], 'has_more' => false, 'can_edit' => false]);
        }

        $data = $update
            ? $request->validate([
                'event_id' => ['present', 'nullable', 'uuid'],
                'expected_event_ids' => ['present', 'array', 'list'],
                'expected_event_ids.*' => ['required', 'uuid', 'distinct:ignore_case'],
            ])
            : $request->validate(['search' => ['nullable', 'string', 'max:255'], 'page' => ['sometimes', 'integer', 'min:1', 'max:100000']]);
        $method = $update ? 'PUT' : 'GET';
        $result = $this->plannerRequest($company, $key, $method, "{$type}/{$document->hashed_id}", $canEdit ? $data : []);
        abort_unless(
            is_array($result['linked'] ?? null)
                && ($update || (is_array($result['events'] ?? null) && is_bool($result['has_more'] ?? null))),
            502,
            'Paynett Events returned an unexpected response.'
        );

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

    private function plannerRequest(Company $company, #[\SensitiveParameter] string $key, string $method, string $path, array $data): array
    {
        $url = rtrim((string) config('services.paynett_events.url'), '/');
        abort_unless(filter_var($url, FILTER_VALIDATE_URL) && parse_url($url, PHP_URL_SCHEME) === 'https', 503, 'Set PAYNETT_EVENTS_URL to the HTTPS planner URL on the Invoice Ninja server.');

        abort_unless(filled($company->company_key), 422, 'Invoice Ninja could not identify the current company.');

        try {
            $response = Http::acceptJson()->withToken($key)->withHeader('X-Invoice-Ninja-Company', $company->company_key)
                ->withoutRedirecting()->connectTimeout(3)->timeout(15)
                ->send($method, "{$url}/api/invoice-ninja/events/{$path}", [$method === 'GET' ? 'query' : 'json' => $data]);
        } catch (ConnectionException) {
            abort(502, $method === 'PUT'
                ? 'Paynett Events did not confirm the change. Refresh the event link before trying again.'
                : 'Could not reach Paynett Events. Try again.');
        }

        $result = $response->json();
        match ($response->status()) {
            401, 403 => abort(422, 'Check the Paynett Events API key, workspace company connection, and Events module.'),
            404 => abort(response()->json([
                'message' => $method === 'PUT'
                    ? 'Paynett Events could not find the selected event.'
                    : 'The Paynett Events integration endpoint is unavailable. Check the planner URL and deployment.',
            ], $method === 'PUT' ? 404 : 502)),
            409 => abort(409, ($result['code'] ?? null) === 'event_occupied'
                ? 'This event already has a different document of this type. Refresh and choose another event.'
                : 'The event link changed. Refresh and confirm the current link before trying again.'),
            503 => abort(503, 'Paynett Events could not complete the request. Refresh before trying again.'),
            422 => abort(422, 'Paynett Events could not link this document. Check the workspace’s Invoice Ninja integration.'),
            default => null,
        };
        abort_unless($response->successful() && is_array($result), 502, 'Paynett Events returned an unexpected response.');

        return $result;
    }
}

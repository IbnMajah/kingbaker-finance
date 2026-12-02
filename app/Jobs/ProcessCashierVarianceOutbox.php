<?php

namespace App\Jobs;

use App\Models\CashierVarianceOutbox;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

class ProcessCashierVarianceOutbox implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 5;

    public function __construct(public int $outboxId)
    {
    }

    public function backoff(): array
    {
        return [60, 300, 900, 3600];
    }

    public function handle(): void
    {
        $event = CashierVarianceOutbox::find($this->outboxId);

        if (!$event || $event->status === 'processed') {
            return;
        }

        $baseUrl = rtrim((string) config('services.hr.base_url'), '/');
        $token = (string) config('services.hr.token');

        if ($baseUrl === '' || $token === '') {
            throw new RuntimeException('HR integration is not configured.');
        }

        $event->update([
            'status' => 'processing',
            'attempts' => $event->attempts + 1,
            'last_error' => null,
        ]);

        try {
            $request = Http::baseUrl($baseUrl)
                ->acceptJson()
                ->asJson()
                ->withToken($token)
                ->connectTimeout((int) config('services.hr.connect_timeout', 3))
                ->timeout((int) config('services.hr.timeout', 10));

            $responses = [];

            foreach ($this->hrRequests($event) as $send) {
                $response = $send($request);
                $responses[] = $response;

                if ($response->clientError() && $response->status() !== 429) {
                    $event->update([
                        'status' => 'failed',
                        'processed_at' => now(),
                        'external_reference' => $response->json('data.id'),
                        'last_error' => mb_substr("HR API returned HTTP {$response->status()}.", 0, 2000),
                    ]);

                    return;
                }

                if (! $response->successful()) {
                    throw new RuntimeException("HR API returned HTTP {$response->status()}.");
                }
            }

            $references = array_values(array_filter(array_map(
                fn ($response) => $response->json('data.id', $response->json('id')),
                $responses
            )));

            $event->update([
                'status' => 'processed',
                'processed_at' => now(),
                'external_reference' => implode(',', $references) ?: null,
                'last_error' => null,
            ]);
        } catch (Throwable $exception) {
            $event->update([
                'status' => 'pending',
                'available_at' => now()->addSeconds($this->backoff()[min($event->attempts - 1, 3)]),
                'last_error' => mb_substr($exception->getMessage(), 0, 2000),
            ]);

            throw $exception;
        }
    }

    /**
     * @return list<callable>
     */
    private function hrRequests(CashierVarianceOutbox $event): array
    {
        if ($event->event_type === 'shortage.reversed') {
            $references = $event->payload['source_references'] ?? [];
            if (! is_array($references) || count($references) < 2) {
                $references = [$event->payload['source_reference']];
            }

            return array_map(fn ($reference) => function ($request) use ($event, $reference) {
                return $request->post(
                    "/api/v1/integration/cash-shortages/{$reference}/reversal",
                    ['reason' => $event->payload['reason']]
                );
            }, $references);
        }

        $allocations = $event->payload['allocations'] ?? null;
        if (is_array($allocations) && count($allocations) > 1) {
            return array_map(fn (array $allocation) => function ($request) use ($event, $allocation) {
                return $request->post('/api/v1/integration/cash-shortages', [
                    'source_reference' => $allocation['source_reference'],
                    'parent_source_reference' => $event->payload['source_reference'],
                    'employee_number' => $allocation['employee_number'],
                    'amount' => $allocation['amount'],
                    'date' => $event->payload['date'],
                    'reason' => $event->payload['reason'],
                    'finance_context' => $event->payload['finance_context'] ?? null,
                ]);
            }, $allocations);
        }

        return [
            fn ($request) => $request->post('/api/v1/integration/cash-shortages', $event->payload),
        ];
    }

    public function failed(?Throwable $exception): void
    {
        CashierVarianceOutbox::whereKey($this->outboxId)->update([
            'status' => 'failed',
            'last_error' => mb_substr($exception?->getMessage() ?? 'Unknown integration error.', 0, 2000),
        ]);
    }
}

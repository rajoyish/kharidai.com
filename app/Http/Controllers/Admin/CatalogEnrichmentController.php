<?php

namespace App\Http\Controllers\Admin;

use App\Enums\CatalogEnrichmentStatus;
use App\Enums\ImportBatchStatus;
use App\Enums\ImportItemStatus;
use App\Http\Controllers\Concerns\FlashesToasts;
use App\Http\Controllers\Controller;
use App\Models\CatalogEnrichment;
use App\Models\ImportBatchItem;
use App\Models\Supplier;
use App\Models\SupplierCatalogExport;
use App\Services\CatalogImport\CatalogEnricher;
use App\Services\CatalogImport\SupplierBatchExporter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * AI enrichment in Admin → Imports: the server-side alternative to step 2's
 * local coding agent. The run happens at the next scheduler tick (see
 * CatalogEnricher); the page polls until the file is ready.
 *
 * The result is an ordinary enriched file. It can be downloaded and put
 * through step 3 like any other, or turned into a batch here, through the
 * same schema and builder as an upload. Either way nothing reaches the store
 * until the batch is approved.
 */
class CatalogEnrichmentController extends Controller
{
    use FlashesToasts;

    /** Latest runs listed on the Imports page. */
    private const RUNS_SHOWN = 8;

    /**
     * The latest enrichment runs that still need the admin, for the Imports
     * page. A finished run whose review is over is left out: one whose batch
     * was applied or rejected, a run of a scan's new items once none of them
     * waits for review any more, and a run of the export that a newer one
     * replaced. A failed run shows only while it is its supplier's newest run
     * and the admin has not dismissed it, so repeated failures do not pile up.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function summaries(): array
    {
        $exportsReadAt = SupplierCatalogExport::query()->pluck('read_at', 'supplier_id');
        $latestExportRunAt = CatalogEnrichment::query()
            ->whereNull('items')
            ->where('status', CatalogEnrichmentStatus::Ready)
            ->groupBy('supplier_id')
            ->selectRaw('supplier_id, max(finished_at) as finished_at')
            ->pluck('finished_at', 'supplier_id');
        $waitingKeys = ImportBatchItem::query()
            ->join('import_batches', 'import_batches.id', '=', 'import_batch_items.import_batch_id')
            ->where('import_batches.status', ImportBatchStatus::Pending)
            ->where('import_batch_items.status', ImportItemStatus::Pending)
            ->get(['import_batches.supplier_id', 'import_batch_items.supplier_item_key'])
            ->groupBy('supplier_id')
            ->map(fn (Collection $items): Collection => $items->pluck('supplier_item_key')->flip());

        $runs = CatalogEnrichment::query()
            ->with(['supplier:id,name', 'requester:id,name', 'importBatch:id,status'])
            ->whereNull('dismissed_at')
            ->latest('updated_at')
            ->latest('id')
            ->get();
        $newestRunIds = $runs->unique('supplier_id')->pluck('id', 'supplier_id');

        return $runs
            ->reject(fn (CatalogEnrichment $enrichment): bool => $enrichment->status === CatalogEnrichmentStatus::Ready
                && $enrichment->import_batch_id !== null
                && $enrichment->importBatch?->status !== ImportBatchStatus::Pending)
            ->reject(function (CatalogEnrichment $enrichment) use ($latestExportRunAt, $waitingKeys, $newestRunIds): bool {
                if ($enrichment->status === CatalogEnrichmentStatus::Failed) {
                    return $newestRunIds[$enrichment->supplier_id] !== $enrichment->id;
                }

                if ($enrichment->status !== CatalogEnrichmentStatus::Ready || $enrichment->import_batch_id !== null) {
                    return false;
                }

                if ($enrichment->isOfExport()) {
                    $latest = $latestExportRunAt[$enrichment->supplier_id] ?? null;

                    return $latest !== null && $enrichment->finished_at?->lt($latest) === true;
                }

                $waiting = $waitingKeys[$enrichment->supplier_id] ?? collect();

                return collect($enrichment->items)->every(fn (array $item): bool => ! $waiting->has($item['key'] ?? ''));
            })
            ->take(self::RUNS_SHOWN)
            ->map(fn (CatalogEnrichment $enrichment): array => [
                'id' => $enrichment->id,
                'supplier_id' => $enrichment->supplier_id,
                'supplier_name' => $enrichment->supplier->name,
                'trigger_label' => $enrichment->trigger->label(),
                'import_batch_id' => $enrichment->import_batch_id,
                'status' => $enrichment->status->value,
                'status_label' => $enrichment->status->label(),
                'error' => $enrichment->error,
                'model' => $enrichment->model,
                'requester_name' => $enrichment->requester?->name,
                'requested_at' => $enrichment->requested_at?->toIso8601String(),
                'started_at' => $enrichment->started_at?->toIso8601String(),
                'starts_at' => $enrichment->requested_at === null ? null : CatalogEnricher::startsAt($enrichment->requested_at)->toIso8601String(),
                'expected_seconds' => $enrichment->last_run_seconds,
                'items_total' => $enrichment->items_total,
                'items_done' => $enrichment->items_done,
                'usage' => [
                    'requests' => $enrichment->requests_count,
                    'input_tokens' => $enrichment->input_tokens,
                    'output_tokens' => $enrichment->output_tokens,
                ],
                'file' => $enrichment->hasResult() ? [
                    'items_count' => count($enrichment->resultItems()),
                    'check' => $enrichment->check,
                    'review_plan' => $enrichment->review_plan ?? [],
                    'finished_at' => $enrichment->finished_at?->toIso8601String(),
                    // The export was scanned again after this file was written.
                    'is_outdated' => $enrichment->isOfExport() && $enrichment->source_read_at !== null
                        && ($exportsReadAt[$enrichment->supplier_id] ?? null) !== null
                        && ! $enrichment->source_read_at->equalTo($exportsReadAt[$enrichment->supplier_id]),
                    'download_name' => $enrichment->downloadName(),
                ] : null,
            ])
            ->values()
            ->all();
    }

    public function store(Request $request, CatalogEnricher $enricher): RedirectResponse
    {
        $validated = $request->validate([
            'supplier_id' => 'required|integer|exists:suppliers,id',
        ]);

        $reason = $enricher->request(Supplier::query()->findOrFail($request->integer('supplier_id')), $request->user());

        $reason === null
            ? $this->toast('success', 'AI enrichment queued. It starts within a minute; this page updates when the file is ready.')
            : $this->toast('error', $reason);

        return redirect()->back();
    }

    public function download(CatalogEnrichment $enrichment, SupplierBatchExporter $exporter): StreamedResponse
    {
        abort_unless($enrichment->hasResult(), 409, 'This enrichment has no file yet.');

        $contents = $exporter->encode($enrichment->result ?? []);

        return response()->streamDownload(function () use ($contents): void {
            echo $contents;
        }, $enrichment->downloadName(), ['Content-Type' => 'application/json; charset=UTF-8', 'Cache-Control' => 'no-store']);
    }

    /**
     * Turn the enriched file into a batch for review, exactly as uploading
     * it in step 3 would.
     */
    public function createBatch(Request $request, CatalogEnrichment $enrichment, CatalogEnricher $enricher): RedirectResponse
    {
        $request->validate(['include_ignored' => 'sometimes|boolean']);

        abort_unless($enrichment->hasResult(), 409, 'This enrichment has no file yet.');

        try {
            $built = $enricher->createBatch($enrichment, $request->user(), $request->boolean('include_ignored'));
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages(['enrichment' => array_slice($exception->validator->errors()->all(), 0, 5)]);
        }

        $this->toast('success', $built['message']);

        return $built['batch_id'] === null
            ? redirect()->route('admin.imports.index')
            : redirect()->route('admin.imports.show', $built['batch_id']);
    }

    /**
     * Clear a failed run from the Imports page. The row stays, because the
     * enricher reads recent failures to skip and resume items.
     */
    public function dismiss(CatalogEnrichment $enrichment): RedirectResponse
    {
        abort_unless($enrichment->status === CatalogEnrichmentStatus::Failed, 409, 'Only a failed run can be dismissed.');

        $enrichment->update(['dismissed_at' => now()]);

        return redirect()->back();
    }

    /**
     * Delete a finished run and its file from the Imports page. A review
     * batch the run made is its own record and stays in step 4. Deleting the
     * newest run of an export also deletes the older ones it replaced, which
     * the page only hid, so they do not reappear in its place. A failed run is
     * dismissed instead: the enricher reads recent failures to resume items.
     */
    public function destroy(CatalogEnrichment $enrichment): RedirectResponse
    {
        abort_unless($enrichment->status === CatalogEnrichmentStatus::Ready, 409, 'Only a finished run can be deleted.');

        if ($enrichment->isOfExport()) {
            CatalogEnrichment::query()
                ->where('supplier_id', $enrichment->supplier_id)
                ->whereNull('items')
                ->where('status', CatalogEnrichmentStatus::Ready)
                ->where('finished_at', '<', $enrichment->finished_at)
                ->delete();
        }

        $enrichment->delete();
        $this->toast('success', "{$enrichment->supplier->name}'s AI enrichment run deleted. The catalog did not change.");

        return redirect()->back();
    }

    /**
     * Ask the AI for proposals for every new item waiting in review, across
     * all suppliers: the batches scans filled before AI enrichment existed.
     */
    public function reviewWaiting(Request $request, CatalogEnricher $enricher): RedirectResponse
    {
        if (($reason = $enricher->blockedReason()) !== null) {
            $this->toast('error', $reason);

            return redirect()->back();
        }

        $queued = $enricher->requestNewItemsForAll($request->user());

        $queued > 0
            ? $this->toast('success', 'AI review queued for '.$queued.' '.Str::plural('supplier', $queued).'. Decisions appear in the waiting batches as each run finishes.')
            : $this->toast('error', 'No new items wait for an AI proposal.');

        return redirect()->back();
    }
}

<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Concerns\FlashesToasts;
use App\Http\Controllers\Controller;
use App\Models\Supplier;
use App\Models\SupplierCatalogExport;
use App\Services\CatalogImport\SupplierBatchExporter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Export a supplier's catalog as an import file from Admin → Imports, the
 * panel's `suppliers:export-batch`. The scan runs at the next scheduler tick
 * (see SupplierBatchExporter); the page polls until the file can be
 * downloaded.
 */
class SupplierCatalogExportController extends Controller
{
    use FlashesToasts;

    /**
     * The latest export of each supplier, for the Imports page. `file`
     * describes the last successful scan, which stays downloadable while a
     * newer export is queued or after one fails.
     *
     * @return list<array<string, mixed>>
     */
    public static function summaries(): array
    {
        return SupplierCatalogExport::query()
            ->with(['supplier:id,name', 'requester:id,name'])
            ->latest('updated_at')
            ->get()
            ->map(fn (SupplierCatalogExport $export): array => [
                'id' => $export->id,
                'supplier_id' => $export->supplier_id,
                'supplier_name' => $export->supplier->name,
                'status' => $export->status->value,
                'status_label' => $export->status->label(),
                'error' => $export->error,
                'requester_name' => $export->requester?->name,
                'requested_at' => $export->requested_at?->toIso8601String(),
                'started_at' => $export->started_at?->toIso8601String(),
                'starts_at' => $export->requested_at === null ? null : SupplierBatchExporter::startsAt($export->requested_at)->toIso8601String(),
                'expected_seconds' => $export->last_run_seconds,
                'file' => $export->hasFile() ? [
                    'items_count' => count($export->items ?? []),
                    'in_stock_count' => count(array_filter($export->items ?? [], fn (array $item): bool => $item['in_stock'])),
                    'unpriced_count' => $export->unpriced_count,
                    'full_catalog' => $export->items_full_catalog,
                    'read_at' => $export->read_at?->toIso8601String(),
                    'download_name' => $export->downloadName(),
                ] : null,
            ])
            ->all();
    }

    public function store(Request $request, SupplierBatchExporter $exporter): RedirectResponse
    {
        $validated = $request->validate([
            'supplier_id' => 'required|integer|exists:suppliers,id',
            'partial' => 'sometimes|boolean',
        ]);

        $reason = $exporter->request(
            Supplier::query()->findOrFail($validated['supplier_id']),
            $request->user(),
            ! $request->boolean('partial'),
        );

        $reason === null
            ? $this->toast('success', 'Export queued. The scan runs within five minutes; this page updates when the file is ready.')
            : $this->toast('error', $reason);

        return redirect()->back();
    }

    public function download(SupplierCatalogExport $export, SupplierBatchExporter $exporter): StreamedResponse
    {
        abort_unless($export->hasFile(), 409, 'This export has no file yet.');

        $contents = $exporter->encode($exporter->file($export->items ?? [], $export->items_full_catalog));

        return response()->streamDownload(function () use ($contents): void {
            echo $contents;
        }, $export->downloadName(), ['Content-Type' => 'application/json; charset=UTF-8', 'Cache-Control' => 'no-store']);
    }
}

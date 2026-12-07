<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\CatalogAuditLog;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Supplier;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Collection;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Catalog changes made by automation and the admin bot, newest first.
 */
class CatalogAuditLogController extends Controller
{
    private const PER_PAGE = 25;

    public function index(): Response
    {
        $supplierNames = Supplier::query()->pluck('name', 'id');

        $logs = CatalogAuditLog::query()
            ->with([
                'user:id,name',
                'auditable' => fn (MorphTo $morphTo) => $morphTo->morphWith([
                    ProductVariant::class => ['product:id,title,slug'],
                ]),
            ])
            ->latest('id')
            ->paginate(self::PER_PAGE)
            ->through(fn (CatalogAuditLog $log): array => [
                'id' => $log->id,
                'source_label' => $log->source->label(),
                'action' => $log->action,
                'subject' => $this->subject($log),
                'user_name' => $log->user?->name,
                'before' => $this->readable($log->before, $supplierNames),
                'after' => $this->readable($log->after, $supplierNames),
                'recorded_at' => $log->created_at?->toIso8601String(),
            ]);

        return Inertia::render('Admin/CatalogAudit/Index', ['logs' => $logs]);
    }

    /**
     * A readable name for what changed, which may since have been deleted.
     */
    private function subject(CatalogAuditLog $log): string
    {
        $auditable = $log->auditable;

        if ($auditable instanceof ProductVariant) {
            return $auditable->product->title.' · '.$auditable->name;
        }

        if ($auditable instanceof Product) {
            return $auditable->title;
        }

        return $auditable === null
            ? class_basename($log->auditable_type).' #'.$log->auditable_id.' (deleted)'
            : class_basename($auditable).' #'.$auditable->getKey();
    }

    /**
     * Show suppliers by name rather than id. Values stay as recorded otherwise.
     *
     * @param  array<string, mixed>|null  $values
     * @param  Collection<int, string>  $supplierNames
     * @return array<string, mixed>|null
     */
    private function readable(?array $values, Collection $supplierNames): ?array
    {
        if ($values === null || ! isset($values['supplier_id'])) {
            return $values;
        }

        $values['supplier_id'] = $supplierNames->get((int) $values['supplier_id'], '#'.$values['supplier_id']);

        return $values;
    }
}

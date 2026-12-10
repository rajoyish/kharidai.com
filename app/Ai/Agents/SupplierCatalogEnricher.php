<?php

namespace App\Ai\Agents;

use App\Services\CatalogImport\ImportBatchSchema;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Attributes\CacheInstructions;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\HasStructuredOutput;
use Laravel\Ai\Promptable;

/**
 * Writes the catalog copy for a few items of a supplier export at a time:
 * the server-side counterpart of the `enrich-supplier-export` skill. The
 * rules are in resources/views/prompts/enrich-supplier-export.blade.php.
 *
 * The instructions carry the rules and the live catalog, both identical for
 * every request of one run, so they are marked for prompt caching and only
 * the first request of a run pays for them in full. CatalogEnricher merges
 * the answers and checks them; nothing here is trusted as is.
 */
#[CacheInstructions]
class SupplierCatalogEnricher implements Agent, HasStructuredOutput
{
    use Promptable;

    /**
     * Decisions the model reports per item, as the skill's review plan names them.
     */
    public const DECISIONS = ['linked', 'ignored', 'sold_out', 'link', 'new_variant', 'new_product'];

    /**
     * @param  string  $catalogJson  The live catalog, from EnrichmentContext.
     */
    public function __construct(private readonly string $catalogJson) {}

    public function instructions(): string
    {
        return view('prompts.enrich-supplier-export', [
            'descriptionMaxLength' => ImportBatchSchema::DESCRIPTION_MAX_LENGTH,
            'productAliases' => (array) config('enrichment.product_aliases', []),
        ])->render()."\n\n# The live catalog\n\n".$this->catalogJson;
    }

    public function maxTokens(): int
    {
        return (int) config('enrichment.max_tokens');
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'items' => $schema->array()->items($schema->object(fn (JsonSchema $schema): array => [
                'key' => $schema->string()->required(),
                'decision' => $schema->string()->enum(self::DECISIONS)->required(),
                'target' => $schema->string()->nullable()->required(),
                'target_id' => $schema->integer()->nullable()->required(),
                'note' => $schema->string()->nullable()->required(),
                'product' => $schema->object(fn (JsonSchema $schema): array => [
                    'title' => $schema->string()->required(),
                    'type' => $schema->string()->enum(['digital', 'physical', 'service'])->required(),
                    'description' => $schema->string()->required(),
                    'seo_title' => $schema->string()->nullable()->required(),
                    'seo_description' => $schema->string()->nullable()->required(),
                    'category_slugs' => $schema->array()->items($schema->string())->required(),
                ])->required(),
                'variant' => $schema->object(fn (JsonSchema $schema): array => [
                    'name' => $schema->string()->required(),
                    'validity_months' => $schema->integer()->nullable()->required(),
                    'details' => $schema->string()->nullable()->required(),
                    'hidden_description' => $schema->string()->nullable()->required(),
                ])->required(),
                'guide' => $schema->object(fn (JsonSchema $schema): array => [
                    'title' => $schema->string()->required(),
                    'content' => $schema->string()->required(),
                ])->nullable()->required(),
            ]))->required(),
            'categories' => $schema->array()->items($schema->object(fn (JsonSchema $schema): array => [
                'name' => $schema->string()->required(),
                'type' => $schema->string()->enum(['digital', 'physical', 'service'])->nullable()->required(),
            ]))->required(),
        ];
    }
}

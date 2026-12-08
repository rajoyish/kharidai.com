<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Reusable members-only terms. A variant linked to a preset keeps a copy of
 * its text in `hidden_description`, so every reader of that column (the
 * storefront, merges, the admin bot, exports) is unchanged.
 *
 * Text already typed into two or more digital variants becomes a preset, and
 * those variants are linked to it. When every one of them that has a validity
 * shares the same one, that validity becomes the preset's auto-assign rule.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('terms_presets', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120);
            $table->text('body');
            $table->unsignedSmallInteger('match_validity_months')->nullable();
            $table->string('match_name_contains', 60)->nullable();
            $table->timestamps();
        });

        Schema::table('product_variants', function (Blueprint $table) {
            $table->foreignId('terms_preset_id')->nullable()->after('hidden_description')
                ->constrained('terms_presets')->nullOnDelete();
        });

        $this->presetRepeatedTerms();
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('product_variants', function (Blueprint $table) {
            $table->dropConstrainedForeignId('terms_preset_id');
        });

        Schema::dropIfExists('terms_presets');
    }

    private function presetRepeatedTerms(): void
    {
        $variants = DB::table('product_variants')
            ->join('products', 'products.id', '=', 'product_variants.product_id')
            ->where('products.type', 'digital')
            ->whereNotNull('product_variants.hidden_description')
            ->where('product_variants.hidden_description', '!=', '')
            ->orderBy('product_variants.id')
            ->get(['product_variants.id', 'product_variants.hidden_description', 'product_variants.validity_months']);

        $now = now();

        foreach ($variants->groupBy('hidden_description') as $body => $group) {
            if ($group->count() < 2) {
                continue;
            }

            $validities = $group->pluck('validity_months')->filter()->unique();

            $presetId = DB::table('terms_presets')->insertGetId([
                'name' => Str::limit(trim(html_entity_decode(strip_tags((string) $body))), 117) ?: 'Untitled terms',
                'body' => $body,
                'match_validity_months' => $validities->count() === 1 && $group->pluck('validity_months')->filter()->count() >= 2
                    ? $validities->first()
                    : null,
                'match_name_contains' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            DB::table('product_variants')->whereIn('id', $group->pluck('id'))->update(['terms_preset_id' => $presetId]);
        }
    }
};

<?php

namespace App\Models;

use App\Enums\ProductType;
use Database\Factories\TermsPresetFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Members-only terms an admin writes once and links to many variants.
 *
 * A linked variant keeps a copy of the body in its own `hidden_description`,
 * which is what the storefront reads; saving the preset rewrites every copy.
 * Editing a linked variant's text by hand unlinks it (see ProductVariant).
 *
 * The optional rule (a validity, a word in the variant's name, or both) lets
 * a new variant pick the preset up on its own. A preset with no rule is only
 * ever assigned by hand.
 *
 * @property int $id
 * @property string $name
 * @property string $body
 * @property int|null $match_validity_months
 * @property string|null $match_name_contains
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['name', 'body', 'match_validity_months', 'match_name_contains'])]
class TermsPreset extends Model
{
    /** @use HasFactory<TermsPresetFactory> */
    use HasFactory;

    protected static function booted(): void
    {
        static::saved(function (TermsPreset $preset): void {
            if ($preset->wasChanged('body')) {
                $preset->syncLinkedVariants();
            }
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'match_validity_months' => 'integer',
        ];
    }

    /**
     * @return HasMany<ProductVariant, $this>
     */
    public function variants(): HasMany
    {
        return $this->hasMany(ProductVariant::class);
    }

    public function hasRule(): bool
    {
        return $this->match_validity_months !== null || filled($this->match_name_contains);
    }

    /**
     * Whether a variant with this name and validity satisfies every part of
     * the rule. The name check ignores case.
     */
    public function matches(string $variantName, ?int $validityMonths): bool
    {
        if (! $this->hasRule()) {
            return false;
        }

        if ($this->match_validity_months !== null && $this->match_validity_months !== $validityMonths) {
            return false;
        }

        return blank($this->match_name_contains) || Str::contains($variantName, $this->match_name_contains, ignoreCase: true);
    }

    /**
     * The preset a new variant should use, or null to leave its terms empty.
     *
     * Only digital products carry members-only terms. A product with its own
     * members-only details gets none either: a variant's terms replace the
     * product's on the storefront, so a rule would hide them.
     *
     * The rule with more parts wins (validity and a name beats either alone);
     * among equals, the oldest preset.
     */
    public static function suggestFor(Product $product, string $variantName, ?int $validityMonths): ?self
    {
        if ($product->type !== ProductType::Digital || filled($product->getAttribute('hidden_description'))) {
            return null;
        }

        return self::query()->orderBy('id')->get()
            ->filter(fn (TermsPreset $preset): bool => $preset->matches($variantName, $validityMonths))
            ->sortByDesc(fn (TermsPreset $preset): int => ($preset->match_validity_months !== null ? 1 : 0) + (filled($preset->match_name_contains) ? 1 : 0))
            ->first();
    }

    /**
     * Copy the body onto every linked variant of a digital product. A query
     * update, so the variants' own "edited by hand" check does not unlink them.
     */
    public function syncLinkedVariants(): int
    {
        return ProductVariant::query()
            ->where('terms_preset_id', $this->id)
            ->whereHas('product', fn ($query) => $query->where('type', ProductType::Digital))
            ->update(['hidden_description' => $this->body, 'updated_at' => now()]);
    }
}

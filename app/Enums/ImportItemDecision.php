<?php

namespace App\Enums;

/**
 * What approving an import batch item does.
 */
enum ImportItemDecision: string
{
    /** Record the change on the linked offer (changed and missing items). */
    case Apply = 'apply';

    /** Link the supplier's item to an existing variant as a new offer. */
    case Link = 'link';

    /** Create a variant on an existing product and link the item to it. */
    case NewVariant = 'new_variant';

    /** Create a hidden product with one variant and link the item to it. */
    case NewProduct = 'new_product';

    /** Leave the catalog alone and stop raising this item. */
    case Skip = 'skip';

    public function label(): string
    {
        return match ($this) {
            self::Apply => 'Apply change',
            self::Link => 'Link to variant',
            self::NewVariant => 'New variant on product',
            self::NewProduct => 'New product',
            self::Skip => 'Skip',
        };
    }
}

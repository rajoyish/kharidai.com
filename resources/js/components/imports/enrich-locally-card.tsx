import { Check, Copy, Download } from 'lucide-react';
import { useEffect, useState } from 'react';
import { categories as categoriesDownload } from '@/actions/App/Http/Controllers/Admin/ImportBatchController';
import type { CatalogExport } from '@/components/imports/catalog-export-card';
import { FormField } from '@/components/procurement/form-field';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Textarea } from '@/components/ui/textarea';
import { useClipboard } from '@/hooks/use-clipboard';

export type CategoryReference = {
    slug: string;
    name: string;
    type: 'digital' | 'physical' | 'service' | null;
};

/** The skill in .claude/skills and .agents/skills that the prompt hands off to. */
const SKILL_NAME = 'enrich-supplier-export';

const COPIED_FEEDBACK_MS = 1500;

/**
 * Step 2: enriching happens off the server, with a coding agent. This card
 * hands over what the agent needs: the category list that
 * `product.category_slugs` is chosen from, and a setup prompt naming the
 * downloaded file and the skill that explains the rules.
 */
export function EnrichLocallyCard({
    categories,
    exports,
}: {
    categories: CategoryReference[];
    exports: CatalogExport[];
}) {
    const withFile = exports.filter((entry) => entry.file !== null);
    const [chosenId, setChosenId] = useState<string>('');
    const chosen =
        withFile.find((entry) => String(entry.id) === chosenId) ?? withFile[0];

    const prompt = setupPrompt(chosen);
    const categoriesJson = JSON.stringify(categories, null, 4);

    return (
        <Card>
            <CardHeader>
                <CardTitle>2. Enrich it locally</CardTitle>
                <CardDescription>
                    Import production into your local database, download both
                    files, open your coding agent in the kharidai.com
                    repository, and paste the prompt. The agent reads the local
                    catalog first, so its titles, variant names, categories and
                    members-only terms match what the store already sells, and
                    writes the terms from each supplier&apos;s product page in
                    plain English. It leaves every <code>key</code>,{' '}
                    <code>name</code>, <code>cost_credits</code> and{' '}
                    <code>in_stock</code> as exported, and ends with a review
                    plan: the decision to pick for each item.
                </CardDescription>
            </CardHeader>
            <CardContent className="grid gap-5">
                <div className="grid gap-2">
                    <p className="text-sm text-muted-foreground">
                        {categories.length === 1
                            ? '1 category'
                            : `${categories.length} categories`}
                        , as <code>slug</code>, <code>name</code> and{' '}
                        <code>type</code>, ordered by slug. A category with no
                        type fits any product type.
                    </p>
                    <div className="flex flex-wrap gap-2">
                        <Button asChild variant="outline">
                            <a href={categoriesDownload.url()} download>
                                <Download />
                                Download categories.json
                            </a>
                        </Button>
                        <CopyTextButton
                            text={categoriesJson}
                            label="Copy as JSON"
                            announcement="Category list copied to clipboard"
                        />
                    </div>
                </div>

                <div className="grid gap-3">
                    {withFile.length > 1 && (
                        <FormField id="prompt_export" label="Prompt for">
                            <Select
                                value={String(chosen?.id ?? '')}
                                onValueChange={(value) =>
                                    setChosenId(String(value))
                                }
                            >
                                <SelectTrigger id="prompt_export">
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    {withFile.map((entry) => (
                                        <SelectItem
                                            key={entry.id}
                                            value={String(entry.id)}
                                        >
                                            {entry.supplier_name}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        </FormField>
                    )}
                    <FormField
                        id="setup_prompt"
                        label="Setup prompt for your coding agent"
                        hint={
                            chosen
                                ? `Fills in ${chosen.file?.download_name}. If your browser renamed the download, fix the path before sending.`
                                : 'Export a supplier first and the prompt names its file. Until then, replace the <placeholders>.'
                        }
                    >
                        <Textarea
                            id="setup_prompt"
                            readOnly
                            value={prompt}
                            className="max-h-72 font-mono text-xs"
                            onFocus={(event) => event.currentTarget.select()}
                        />
                    </FormField>
                    <div>
                        <CopyTextButton
                            text={prompt}
                            label="Copy prompt"
                            announcement="Setup prompt copied to clipboard"
                        />
                    </div>
                </div>
            </CardContent>
        </Card>
    );
}

/**
 * What the admin pastes into a coding agent. It names the skill by path as
 * well as by name, so an agent that does not load skills on its own still
 * reads the rules.
 */
function setupPrompt(entry: CatalogExport | undefined): string {
    const file = entry?.file ?? null;
    const exportName =
        file?.download_name ?? '<supplier>-batch-<timestamp>.json';
    const enrichedName = exportName.replace(/\.json$/, '.enriched.json');
    const supplier = entry
        ? `${entry.supplier_name} (supplier id ${entry.supplier_id})`
        : '<supplier name> (supplier id <id>)';
    const contents = file
        ? `${file.items_count} priced ${file.items_count === 1 ? 'item' : 'items'}, ${file.in_stock_count} in stock, ${file.full_catalog ? 'full catalog' : 'partial file'}`
        : '<what the export holds>';

    return [
        `Use the ${SKILL_NAME} skill (.claude/skills/${SKILL_NAME}/SKILL.md in this repository) to enrich a supplier catalog export for Admin → Imports.`,
        '',
        `Supplier: ${supplier}`,
        `Export: ~/Downloads/${exportName} (${contents})`,
        'Categories: ~/Downloads/categories.json',
        '',
        "My local database is a fresh import of production. Before writing anything, read it as the skill's step 1 describes: this supplier's existing offers, every product and variant, the categories, the terms presets and the house style. Run read-only queries only.",
        "Match every item to the live catalog: reuse an existing product's exact title, type, description and categories, follow its variant naming, keep members-only terms that the product or a terms preset already covers null, and never add a duplicate of a product or guide that already exists.",
        "Also read the products other suppliers already have waiting for review and the product aliases, as step 1 describes, and name everything canonically (the skill's Canonical names): one product per brand with its plans as variants, the same title and variant name for the same offering everywhere, and the identical name when this supplier lists one offering twice. After upload the server keeps one product per title and one variant per name, links other suppliers' offers to the same variant so the cheapest is bought from, and skips this supplier's pricier duplicate.",
        '',
        "The product description and SEO fields are guest-facing: one paragraph pitching the product's value and core capabilities as an official listing the brand itself would approve, never mentioning fulfillment or activation methods, sources or suppliers, warranty, prices, discounts or promotions, or unofficial routes, as the skill's Guest-facing copy section describes. Those notes belong in the members-only terms or the guide.",
        "Each item's supplier_description is the supplier's own product page. Use it as the source for the product description, the members-only terms (variant.hidden_description) and the guide, as the skill's section 4 describes. Carry over every fact a buyer needs after purchase: what they receive and its format, delivery, requirements such as region, VPN or device limits, activation steps, warranty and rules. Rewrite them in plain English: short sentences, one fact per line, correct spelling, no emojis, no ALL CAPS. Drop the supplier's name, handles, contact lines, prices, stock counts, hype and links other than the product's own official site, write \"Contact us\" where the buyer needs help, and never add a fact the page does not state.",
        '',
        `Write the result to ~/Downloads/${enrichedName}. Leave the downloaded files unchanged and keep both out of the repository.`,
        'Keep every key, name, cost_credits and in_stock exactly as exported, and keep every item.',
        `Validate with: php artisan suppliers:validate-batch ~/Downloads/${enrichedName} --supplier=${entry?.supplier_id ?? '<id>'}`,
        'Read the review preview that command prints (one New product per product, duplicates skipped at the higher price) and fix any title or variant name it shows split or merged by mistake.',
        'Then give me the report the skill describes, with the review plan from the preview. I will upload the file myself.',
    ].join('\n');
}

function CopyTextButton({
    text,
    label,
    announcement,
}: {
    text: string;
    label: string;
    announcement: string;
}) {
    const [, copy] = useClipboard();
    const [hasCopied, setHasCopied] = useState(false);

    useEffect(() => {
        if (!hasCopied) {
            return;
        }

        const timeout = setTimeout(
            () => setHasCopied(false),
            COPIED_FEEDBACK_MS,
        );

        return () => clearTimeout(timeout);
    }, [hasCopied]);

    return (
        <>
            <Button
                type="button"
                variant="outline"
                onClick={async () => {
                    if (await copy(text)) {
                        setHasCopied(true);
                    }
                }}
            >
                {hasCopied ? <Check /> : <Copy />}
                {hasCopied ? 'Copied' : label}
            </Button>
            <span aria-live="polite" className="sr-only">
                {hasCopied ? announcement : ''}
            </span>
        </>
    );
}

<?php

namespace App\Http\Middleware;

use App\Enums\MenuLocation;
use App\Enums\ProductType;
use App\Http\Controllers\Settings\MobileNumberController;
use App\Models\Cart;
use App\Models\Category;
use App\Models\MenuItem;
use App\Models\Notice;
use App\Models\Page;
use App\Models\PaymentMethod;
use App\Models\Post;
use App\Models\Product;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Inertia\Inertia;
use Inertia\Middleware;
use Symfony\Component\HttpFoundation\Response;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Handle the incoming request, turning a plain session flash into a toast.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $this->toastSessionFlash($request);

        return parent::handle($request, $next);
    }

    /**
     * Controllers that redirect `->with('success', ...)` or `->with('error', ...)`
     * flash a plain session value, but the toaster only reads Inertia's `toast`
     * flash. Hand such a message on as a toast, unless the request already
     * carries one, so either style reaches the screen. An error wins over a
     * success when both are present.
     */
    private function toastSessionFlash(Request $request): void
    {
        if (! $request->hasSession() || array_key_exists('toast', Inertia::getFlashed($request))) {
            return;
        }

        foreach (['error', 'success'] as $type) {
            $message = $request->session()->get($type);

            if (is_string($message) && $message !== '') {
                Inertia::flash('toast', ['type' => $type, 'message' => $message]);

                return;
            }
        }
    }

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        $siteName = config('app.name');

        $user = $request->user();

        // Wrapped in a closure so partial reloads that do not ask for the badge
        // never pay for the query. Every authenticated request goes through here,
        // so on a slow database that one round trip is worth skipping.
        $cartCount = $user === null
            ? 0
            : function () use ($user): int {
                $cart = Cart::query()
                    ->where('user_id', $user->id)
                    ->withSum('items', 'quantity')
                    ->first();

                return (int) ($cart?->getAttribute('items_sum_quantity') ?? 0);
            };

        $shared = [
            ...parent::share($request),
            'name' => $siteName,
            'auth' => [
                'user' => $user ? $user->only('id', 'name', 'email', 'avatar', 'is_admin') : null,
            ],
            'cartCount' => $cartCount,
            // Drives the banner prompting users for a WhatsApp-reachable
            // number. Guests are never prompted, and dismissal is remembered
            // for the current login only.
            'requiresMobileNumber' => $user !== null
                && blank($user->mobile_number)
                && ! $request->session()->get(MobileNumberController::DISMISSED_SESSION_KEY, false),
            // The oldest published notice this user has not closed yet. Only the
            // panel layout renders it, as a popup; the next one surfaces once
            // this one is dismissed.
            'pendingNotice' => $user === null
                ? null
                : fn (): ?array => Notice::query()
                    ->visibleTo($user)
                    ->notDismissedBy($user)
                    ->oldest('published_at')
                    ->first(['id', 'title', 'body', 'published_at'])
                    ?->only(['id', 'title', 'body']),
            'sidebarOpen' => ! $request->hasCookie('sidebar_state') || $request->cookie('sidebar_state') === 'true',
            'sidebarCollapsedSections' => $this->sidebarCollapsedSections($request),
            // The QR payment panel appears on several pages and will appear on
            // more, so which providers are in service is shared everywhere
            // rather than wired up per page.
            'paymentMethods' => fn (): array => PaymentMethod::shared(),
            'seo' => [
                'name' => $siteName,
                'title' => $siteName,
                'description' => 'Shop digital goods, premium subscriptions, professional services, and physical products from Kharidai, Nepal\'s premier digital and physical marketplace.',
                'image' => asset('kharidai_og.png'),
                'imageAlt' => $siteName.' marketplace preview',
                'url' => $request->url(),
                'type' => 'website',
                'robots' => $request->routeIs('home', 'products.show', 'blog.index', 'blog.show', 'pages.show') ? 'index,follow' : 'noindex,nofollow',
                'twitterCard' => 'summary_large_image',
            ],
        ];

        // Storefront navigation is only consumed by the public storefront layout,
        // so it is shared exclusively on those routes.
        if ($request->routeIs('home', 'categories.show', 'products.show', 'digital-products.index', 'physical-products.index', 'services.index', 'blog.index', 'blog.show', 'pages.show')) {
            $shared['storefront'] = function (): array {
                $pages = $this->storefrontPages();

                /** @param  list<array{title: string, slug: string, show_in_nav: bool, show_in_footer: bool}>  $pages */
                $visibleOn = fn (array $pages, string $surface): array => array_values(array_map(
                    fn (array $page): array => ['title' => $page['title'], 'slug' => $page['slug']],
                    array_filter($pages, fn (array $page): bool => $page[$surface]),
                ));

                return [
                    'groups' => $this->storefrontNavigation(),
                    'menu' => $this->menu(MenuLocation::Header),
                    'navPages' => $visibleOn($pages, 'show_in_nav'),
                    'footerPages' => $visibleOn($pages, 'show_in_footer'),
                    // The blog is only linked once there is something to read.
                    'hasBlogPosts' => Post::query()->published()->exists(),
                ];
            };
        }

        return $shared;
    }

    /**
     * Published CMS pages in menu order, with their per-surface visibility.
     *
     * @return list<array{title: string, slug: string, show_in_nav: bool, show_in_footer: bool}>
     */
    private function storefrontPages(): array
    {
        return Cache::rememberForever('storefront_pages', function (): array {
            return array_values(
                Page::query()
                    ->published()
                    ->ordered()
                    ->get(['title', 'slug', 'show_in_nav', 'show_in_footer'])
                    ->map(fn (Page $page): array => [
                        'title' => $page->title,
                        'slug' => $page->slug,
                        'show_in_nav' => $page->show_in_nav,
                        'show_in_footer' => $page->show_in_footer,
                    ])
                    ->all()
            );
        });
    }

    /**
     * The admin-built menu for a location, as a two-level tree of links.
     *
     * Inactive items are skipped, as are items that resolve to nothing — a link
     * to a page that has since been unpublished or deleted — unless they still
     * carry a dropdown, in which case the parent survives as a plain label. An
     * empty list means no menu has been built, and the storefront falls back to
     * listing the pages flagged `show_in_nav`.
     *
     * Each element has the shape `array{id: int, label: string, href: string|null,
     * opensInNewTab: bool, children: list<array{id: int, label: string, href: string,
     * opensInNewTab: bool}>}`.
     *
     * @return list<mixed>
     */
    private function menu(MenuLocation $location): array
    {
        return Cache::rememberForever(
            MenuItem::CACHE_KEY_PREFIX.$location->value,
            function () use ($location): array {
                $items = MenuItem::query()
                    ->forLocation($location)
                    ->where('is_active', true)
                    ->with('page:id,slug,is_published,published_at')
                    ->ordered()
                    ->get();

                $childrenByParent = $items->whereNotNull('parent_id')->groupBy('parent_id');

                $link = fn (MenuItem $item): array => [
                    'id' => $item->id,
                    'label' => $item->label,
                    'href' => $item->resolveHref(),
                    'opensInNewTab' => $item->opens_in_new_tab,
                ];

                return array_values(
                    $items
                        ->whereNull('parent_id')
                        ->map(function (MenuItem $item) use ($childrenByParent, $link): array {
                            $children = array_values(
                                $childrenByParent
                                    ->get($item->id, collect())
                                    ->map($link)
                                    ->filter(fn (array $child): bool => $child['href'] !== null)
                                    ->all()
                            );

                            return [...$link($item), 'children' => $children];
                        })
                        ->filter(fn (array $item): bool => $item['href'] !== null || $item['children'] !== [])
                        ->all()
                );
            },
        );
    }

    /**
     * Storefront navigation grouped by product type — "Digital Products",
     * "Physical Products" and "Services" — each holding that type's category
     * tree. Cached forever and transparently rebuilt whenever the cached payload
     * is missing or corrupt. Branches with no visible, in-stock products at any
     * depth are pruned; any categories without a recognised type fall under
     * "More" so nothing silently disappears from the menu.
     *
     * Each element has the shape `array{type: string, label: string, categories:
     * list<array{id: int, name: string, slug: string, children?: array<int, mixed>}>}`.
     * The type is widened to `list<mixed>` because the cached branch returns an
     * unvalidated payload; the strict shape is enforced by the frontend types.
     *
     * @return list<mixed>
     */
    private function storefrontNavigation(): array
    {
        $cached = Cache::get(Category::STOREFRONT_NAVIGATION_CACHE_KEY);

        if (is_array($cached) && array_is_list($cached)) {
            return $cached;
        }

        $all = Category::query()
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get(['id', 'name', 'slug', 'parent_id', 'type']);

        $visibleIds = Category::query()
            ->whereHas(
                'products',
                fn (Builder $query) => Product::whereListable($query),
            )
            ->pluck('id')
            ->flip();

        $childrenByParent = $all->groupBy('parent_id');

        $build = function (Category $category) use (&$build, $childrenByParent, $visibleIds): ?array {
            $children = $childrenByParent->get($category->id, collect())
                ->map(fn (Category $child): ?array => $build($child))
                ->filter()
                ->values();

            if (! $visibleIds->has($category->id) && $children->isEmpty()) {
                return null;
            }

            $node = [
                'id' => $category->id,
                'name' => $category->name,
                'slug' => $category->slug,
            ];

            if ($children->isNotEmpty()) {
                $node['children'] = $children->all();
            }

            return $node;
        };

        $topLevel = $all->whereNull('parent_id');

        $labels = [
            ProductType::Digital->value => ProductType::Digital->pluralLabel(),
            ProductType::Physical->value => ProductType::Physical->pluralLabel(),
            ProductType::Service->value => ProductType::Service->pluralLabel(),
        ];

        $groupFor = fn (callable $filter): array => $topLevel
            ->filter($filter)
            ->map(fn (Category $category): ?array => $build($category))
            ->filter()
            ->values()
            ->all();

        $groups = [];

        foreach ($labels as $typeValue => $label) {
            $categories = $groupFor(fn (Category $category): bool => $category->type?->value === $typeValue);

            if (! empty($categories)) {
                $groups[] = ['type' => $typeValue, 'label' => $label, 'categories' => $categories];
            }
        }

        $others = $groupFor(fn (Category $category): bool => ! array_key_exists((string) $category->type?->value, $labels));

        if (! empty($others)) {
            $groups[] = ['type' => 'more', 'label' => 'More', 'categories' => $others];
        }

        Cache::forever(Category::STOREFRONT_NAVIGATION_CACHE_KEY, $groups);

        return $groups;
    }

    /**
     * Read which sidebar sections the user folded away. The cookie is written
     * by the client, so only short slug-like keys are kept.
     *
     * @return list<string>
     */
    private function sidebarCollapsedSections(Request $request): array
    {
        $cookie = $request->cookie('sidebar_collapsed_sections');

        if (! is_string($cookie) || $cookie === '') {
            return [];
        }

        return collect(explode(',', $cookie))
            ->filter(fn (string $section): bool => preg_match('/^[a-z][a-z-]{0,31}$/', $section) === 1)
            ->unique()
            ->take(20)
            ->values()
            ->all();
    }
}

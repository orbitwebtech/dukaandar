<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Organization;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Store;
use App\Models\StoreUser;
use App\Models\User;
use App\Support\Permissions;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\BuildsIsolatedSqliteSchema;
use Tests\TestCase;

/**
 * Medium #3 (Products): "+ Add New Category" on the product form.
 *  - POST /categories returns the new category as one-time Inertia flash data (page.flash.newCategory) on the
 *    redirect back to the form, so the form can select it; validation errors come back as errors.name.
 *  - The frontend's shared permissions (auth.currentStore.permissions) are the EFFECTIVE permissions, resolved
 *    like User::hasPermission() (role defaults when a member has no saved list), so can('categories.create') is right.
 * Requests use Inertia headers, as the browser's router.post does. Client-side callbacks: tests/js/newCategory.test.mjs.
 * The isolated SQLite schema lacks the 'sales' store_user role; manager/employee cover role defaults.
 */
class AddNewCategoryTest extends TestCase
{
    use BuildsIsolatedSqliteSchema;

    private const S = '/store/store-a';

    private Organization $org;
    private User $owner;
    private Store $store;
    private Store $other;
    private Product $shirt;     // simple
    private Product $saree;     // variable
    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildIsolatedSqliteSchema();
        $this->withoutVite();

        $this->org = Organization::create(['name' => 'Org', 'status' => 'active', 'billing_cycle' => 'monthly', 'subscription_ends_at' => now()->addMonth()]);
        $this->owner = $this->user('owner');
        $this->org->update(['owner_user_id' => $this->owner->id]);
        $this->store = Store::create(['organization_id' => $this->org->id, 'name' => 'Store A', 'slug' => 'store-a', 'status' => 'active']);
        $this->other = Store::create(['organization_id' => $this->org->id, 'name' => 'Store B', 'slug' => 'store-b', 'status' => 'active']);
        Category::create(['store_id' => $this->store->id, 'name' => 'Shirts']);

        $this->shirt = Product::create(['store_id' => $this->store->id, 'name' => 'Linen Shirt', 'sku' => 'SHIRT', 'type' => 'simple',
            'selling_price' => 250.5, 'cost_price' => 100.25, 'stock_qty' => 10, 'low_stock_threshold' => 3, 'status' => 'active']);
        $this->saree = Product::create(['store_id' => $this->store->id, 'name' => 'Silk Saree', 'sku' => 'SAREE', 'type' => 'variable', 'stock_qty' => 0, 'status' => 'active']);
        ProductVariant::create(['product_id' => $this->saree->id, 'store_id' => $this->store->id, 'sku' => 'SAREE-RED', 'attributes' => ['Color' => 'Red'],
            'price' => 900.5, 'cost_price' => 500.25, 'stock_qty' => 4, 'low_stock_threshold' => 2, 'is_default' => true]);

        $this->actingAs($this->owner);
    }

    // ------------------------------------------------------------------ helpers

    private function user(string $name): User
    {
        $this->n++;
        return User::create(['organization_id' => $this->org->id, 'system_role' => 'member', 'email_verified_at' => now(),
            'name' => $name, 'email' => "{$name}{$this->n}@test.local", 'password' => 'password']);
    }

    private function member(string $role, ?array $permissions): User
    {
        $u = $this->user($role);
        StoreUser::create(['store_id' => $this->store->id, 'user_id' => $u->id, 'role' => $role, 'permissions' => $permissions]);
        return $u;
    }

    private function inertiaHeaders(): array
    {
        $version = app(\App\Http\Middleware\HandleInertiaRequests::class)->version(request());
        return ['X-Inertia' => 'true', 'X-Inertia-Version' => (string) $version, 'X-Requested-With' => 'XMLHttpRequest'];
    }

    /** Like the form's router.post: post from $fromPath, then follow the redirect; returns [post response, next page JSON]. */
    private function createFrom(string $fromPath, array $data): array
    {
        $this->get(self::S . $fromPath);   // the form page is the "previous" URL, as in the browser
        $post = $this->withHeaders($this->inertiaHeaders() + ['Referer' => 'http://localhost' . self::S . $fromPath])
            ->post(self::S . '/categories', $data);
        $next = $post->isRedirect() ? $this->withHeaders($this->inertiaHeaders())->get($post->headers->get('Location')) : null;
        return [$post, $next];
    }

    private function sharedPermissions(TestResponse $page): array
    {
        return $page->viewData('page')['props']['auth']['currentStore']['permissions'];
    }

    private function newSimple(array $over = []): array
    {
        return $over + ['name' => 'New Kurta', 'sku' => 'NEW-1', 'barcode' => '', 'type' => 'simple', 'category_id' => null, 'description' => '',
            'cost_price' => 50.25, 'tax_rate' => 0, 'selling_price' => 99.5, 'stock_qty' => 3, 'low_stock_threshold' => 5, 'status' => 'active', 'variants' => []];
    }

    private function newVariable(array $over = []): array
    {
        return $over + ['name' => 'New Lehenga', 'sku' => 'LEH-1', 'barcode' => '', 'type' => 'variable', 'category_id' => null, 'description' => '',
            'cost_price' => '', 'tax_rate' => 0, 'selling_price' => '', 'stock_qty' => '', 'low_stock_threshold' => 5, 'status' => 'active',
            'variants' => [['sku' => 'LEH-1-M', 'barcode' => '', 'price' => 1200.5, 'cost_price' => 800.25, 'stock_qty' => 2, 'low_stock_threshold' => 1, 'is_default' => true,
                'attributes' => [['key' => 'Size', 'value' => 'M']]]]];
    }

    private function editForm(Product $p, array $over = []): array
    {
        $p = $p->fresh()->load('variants');
        return $over + ['name' => $p->name, 'sku' => $p->sku, 'barcode' => '', 'type' => $p->type, 'category_id' => $p->category_id, 'description' => '',
            'cost_price' => $p->cost_price ?? '', 'tax_rate' => $p->tax_rate, 'selling_price' => $p->selling_price ?? '', 'stock_qty' => $p->stock_qty,
            'stock_qty_original' => $p->stock_qty, 'low_stock_threshold' => $p->low_stock_threshold ?? 5, 'status' => $p->status,
            'variants' => $p->variants->map(fn ($v) => ['id' => $v->id, 'sku' => $v->sku, 'barcode' => '', 'price' => $v->price, 'cost_price' => $v->cost_price,
                'stock_qty' => $v->stock_qty, 'stock_qty_original' => $v->stock_qty, 'low_stock_threshold' => $v->low_stock_threshold, 'is_default' => $v->is_default,
                'attributes' => collect($v->attributes)->map(fn ($val, $key) => ['key' => $key, 'value' => $val])->values()->all()])->all()];
    }

    // ------------------------------------------------------------------ 1-5. creation + flash

    public function test_create_from_product_create_page_returns_to_it_with_new_category_flash(): void
    {
        [$post, $next] = $this->createFrom('/products/create', ['name' => 'Belts']);
        $cat = Category::where('name', 'Belts')->sole();

        $post->assertRedirect(self::S . '/products/create');
        $next->assertOk();
        $this->assertSame('Vendor/Products/Form', $next->json('component'));
        $this->assertSame(['id' => $cat->id, 'name' => 'Belts'], $next->json('flash.newCategory'));
        $this->assertSame('Category created.', $next->json('props.flash.success'));                 // unchanged message
        $this->assertContains('Belts', collect($next->json('props.categories'))->pluck('name')->all());  // option in the list
        $this->assertSame([], $next->json('props.errors'));
    }

    public function test_create_from_product_edit_page_returns_to_it_with_new_category_flash(): void
    {
        foreach ([$this->shirt, $this->saree] as $p) {
            [$post, $next] = $this->createFrom("/products/{$p->id}/edit", ['name' => "Cat for {$p->sku}"]);
            $cat = Category::where('name', "Cat for {$p->sku}")->sole();
            $post->assertRedirect(self::S . "/products/{$p->id}/edit");
            $this->assertSame(['id' => $cat->id, 'name' => $cat->name], $next->json('flash.newCategory'));
            $this->assertSame($p->id, $next->json('props.product.id'));
        }
    }

    public function test_flash_is_one_time(): void
    {
        [, $next] = $this->createFrom('/products/create', ['name' => 'Belts']);
        $this->assertNotNull($next->json('flash.newCategory'));

        $again = $this->withHeaders($this->inertiaHeaders())->get(self::S . '/products/create');
        $this->assertNull($again->json('flash.newCategory'));
        $this->assertNull($again->json('props.flash.success'));
    }

    public function test_name_is_trimmed_and_category_is_created_in_the_current_store_only(): void
    {
        Category::create(['store_id' => $this->other->id, 'name' => 'Belts']);   // same name in another store: not a duplicate here
        [, $next] = $this->createFrom('/products/create', ['name' => '  Belts  ', 'store_id' => $this->other->id]);

        $cat = Category::where('store_id', $this->store->id)->where('name', 'Belts')->sole();
        $this->assertSame(['id' => $cat->id, 'name' => 'Belts'], $next->json('flash.newCategory'));
        $this->assertSame(1, Category::where('store_id', $this->other->id)->count());          // store B untouched (posted store_id ignored)
    }

    public function test_cannot_create_a_category_in_a_store_the_user_does_not_belong_to(): void
    {
        $outsider = $this->user('outsider');
        $outsider->stores()->attach($this->other->id, ['role' => 'manager', 'permissions' => null]);
        $this->actingAs($outsider)->post(self::S . '/categories', ['name' => 'Sneaky'])->assertForbidden();
        $this->assertSame(0, Category::where('name', 'Sneaky')->count());
    }

    // ------------------------------------------------------------------ 6-10. validation errors

    public function test_validation_errors_come_back_as_name_errors_and_nothing_is_created(): void
    {
        $count = Category::count();
        foreach ([
            'duplicate' => ['Shirts', 'This category already exists.'],
            'duplicate, untrimmed' => ['  Shirts ', 'This category already exists.'],
            'empty' => ['', 'The name field is required.'],
            'whitespace only' => ['    ', 'The name field is required.'],
            'too long' => [str_repeat('x', 256), 'The name field must not be greater than 255 characters.'],
        ] as $case => [$name, $message]) {
            [$post, $next] = $this->createFrom('/products/create', ['name' => $name]);
            $post->assertRedirect(self::S . '/products/create');
            $this->assertSame(['name' => $message], $next->json('props.errors'), $case);
            $this->assertNull($next->json('flash.newCategory'), $case);
            $this->assertNull($next->json('props.flash.success'), $case);
        }
        $this->assertSame($count, Category::count());
    }

    public function test_255_characters_is_accepted(): void
    {
        [, $next] = $this->createFrom('/products/create', ['name' => str_repeat('y', 255)]);
        $this->assertSame([], $next->json('props.errors'));
        $this->assertSame(str_repeat('y', 255), $next->json('flash.newCategory.name'));
    }

    // ------------------------------------------------------------------ 11-15. permissions

    public function test_explicit_categories_create_permission_can_create(): void
    {
        $this->actingAs($this->member('employee', ['products.read', 'products.create', 'categories.read', 'categories.create']));
        [, $next] = $this->createFrom('/products/create', ['name' => 'Explicit']);
        $this->assertSame('Explicit', $next->json('flash.newCategory.name'));
    }

    public function test_role_default_categories_create_permission_can_create(): void
    {
        $this->actingAs($this->member('manager', null));   // no saved list: manager defaults include categories.create
        [, $next] = $this->createFrom('/products/create', ['name' => 'Via Defaults']);
        $this->assertSame('Via Defaults', $next->json('flash.newCategory.name'));
    }

    public function test_without_effective_categories_create_the_request_is_refused(): void
    {
        foreach ([
            'explicit list without it' => $this->member('employee', ['products.read', 'products.create', 'categories.read']),
            'role defaults without it (employee)' => $this->member('employee', null),
            'saved empty list' => $this->member('manager', []),
        ] as $case => $u) {
            // crafted request straight to the endpoint (no form, no Referer)
            $this->actingAs($u)->withHeaders($this->inertiaHeaders())->post(self::S . '/categories', ['name' => "Nope {$case}"])->assertForbidden();
            $this->actingAs($u)->post(self::S . '/categories', ['name' => "Nope {$case}"])->assertForbidden();
        }
        $this->assertSame(0, Category::where('name', 'like', 'Nope%')->count());
    }

    public function test_backend_middleware_is_still_on_the_category_store_route(): void
    {
        $mw = app('router')->getRoutes()->getByName('categories.store')->gatherMiddleware();
        $this->assertContains('store.can:categories.create', $mw);
        $this->assertContains('store.access', $mw);
    }

    public function test_shared_permissions_are_the_effective_permissions(): void
    {
        // owner: everything
        $this->assertEqualsCanonicalizing(Permissions::all(), $this->sharedPermissions($this->get(self::S . '/products')));

        // role defaults (no saved list) -> the role's defaults, incl. categories.create for a manager
        $this->actingAs($this->member('manager', null));
        $perms = $this->sharedPermissions($this->get(self::S . '/products/create'));
        $this->assertEqualsCanonicalizing(Permissions::defaultsFor('manager'), $perms);
        $this->assertContains('categories.create', $perms);

        // employee defaults: products.read but no categories.create
        $this->actingAs($this->member('employee', null));
        $perms = $this->sharedPermissions($this->get(self::S . '/products'));
        $this->assertEqualsCanonicalizing(Permissions::defaultsFor('employee'), $perms);
        $this->assertNotContains('categories.create', $perms);

        // explicit list -> exactly that list
        $this->actingAs($this->member('employee', ['products.read', 'categories.create']));
        $this->assertSame(['products.read', 'categories.create'], $this->sharedPermissions($this->get(self::S . '/products')));
    }

    public function test_shared_permissions_match_has_permission_for_every_permission(): void
    {
        $users = [
            $this->owner,
            $this->member('manager', null),
            $this->member('employee', null),
            $this->member('employee', ['products.read', 'products.create', 'categories.read']),
            $this->member('manager', ['products.read']),
        ];
        foreach ($users as $u) {
            $shared = $u->permissionsIn($this->store);
            foreach (Permissions::all() as $perm) {
                $this->assertSame($u->hasPermission($this->store, $perm), in_array($perm, $shared, true), "user {$u->name}: {$perm}");
            }
        }
        $stranger = $this->user('stranger');
        $this->assertSame([], $stranger->permissionsIn($this->store));
        $this->assertFalse($stranger->hasPermission($this->store, 'products.read'));
    }

    public function test_has_permission_behaviour_is_unchanged(): void
    {
        $this->assertTrue($this->owner->hasPermission($this->store, 'categories.create'));
        $this->assertTrue($this->owner->hasPermission($this->store, 'anything.custom'));            // owner short-circuit kept
        $this->assertTrue($this->member('manager', null)->hasPermission($this->store, 'categories.create'));
        $this->assertFalse($this->member('employee', null)->hasPermission($this->store, 'categories.create'));
        $this->assertTrue($this->member('employee', null)->hasPermission($this->store, 'products.read'));
        $this->assertFalse($this->member('manager', [])->hasPermission($this->store, 'products.read')); // saved empty list = none
        $this->assertTrue($this->member('employee', ['categories.create'])->hasPermission($this->store, 'categories.create'));
    }

    // ------------------------------------------------------------------ 16-21. product forms with the new category

    public function test_create_simple_and_variable_products_with_a_newly_created_category(): void
    {
        [, $next] = $this->createFrom('/products/create', ['name' => 'Fresh']);
        $id = $next->json('flash.newCategory.id');

        $this->post(self::S . '/products', $this->newSimple(['category_id' => $id]))->assertSessionHasNoErrors();
        $this->post(self::S . '/products', $this->newVariable(['category_id' => $id]))->assertSessionHasNoErrors();
        $this->assertSame($id, Product::where('sku', 'NEW-1')->sole()->category_id);
        $this->assertSame($id, Product::where('sku', 'LEH-1')->sole()->category_id);
        $this->assertSame(1, Product::where('sku', 'LEH-1')->sole()->variants()->count());
    }

    public function test_edit_simple_and_variable_products_to_a_newly_created_category(): void
    {
        foreach ([$this->shirt, $this->saree] as $p) {
            [, $next] = $this->createFrom("/products/{$p->id}/edit", ['name' => "Edit {$p->sku}"]);
            $id = $next->json('flash.newCategory.id');
            $this->put(self::S . "/products/{$p->id}", $this->editForm($p, ['category_id' => $id]))->assertSessionHasNoErrors();
            $this->assertSame($id, $p->fresh()->category_id);
        }
        $this->assertSame(10, $this->shirt->fresh()->stock_qty);
        $this->assertSame(4, $this->saree->variants()->sole()->stock_qty);
    }

    public function test_creating_a_category_does_not_change_the_product_being_edited(): void
    {
        $before = json_encode([$this->shirt->fresh()->toArray(), $this->saree->fresh()->load('variants')->toArray()]);
        $this->createFrom("/products/{$this->shirt->id}/edit", ['name' => 'Side Effect?']);
        $this->createFrom("/products/{$this->saree->id}/edit", ['name' => 'Side Effect 2?']);
        $this->assertSame($before, json_encode([$this->shirt->fresh()->toArray(), $this->saree->fresh()->load('variants')->toArray()]));
    }

    public function test_product_form_lists_only_this_stores_categories(): void
    {
        Category::create(['store_id' => $this->other->id, 'name' => 'Other Store Cat']);
        $names = collect($this->get(self::S . '/products/create')->viewData('page')['props']['categories'])->pluck('name')->all();
        $this->assertSame(['Shirts'], $names);
    }

    // ------------------------------------------------------------------ 22-24. other protections unchanged

    public function test_issue_2_foreign_category_still_refused_on_product_save(): void
    {
        $foreign = Category::create(['store_id' => $this->other->id, 'name' => 'Foreign']);
        $this->post(self::S . '/products', $this->newSimple(['category_id' => $foreign->id]))
            ->assertSessionHasErrors(['category_id' => 'The selected category id is invalid.']);
        $this->assertSame(0, Product::where('sku', 'NEW-1')->count());
    }

    public function test_issue_1_products_read_still_enforced(): void
    {
        $this->actingAs($this->member('manager', ['categories.create']))->get(self::S . '/products')->assertForbidden();
        $mw = fn (string $name) => app('router')->getRoutes()->getByName($name)->gatherMiddleware();
        $this->assertContains('store.can:products.read', $mw('products.index'));
        $this->assertContains('store.can:products.read', $mw('products.show'));
    }

    public function test_categories_page_create_rename_delete_unchanged(): void
    {
        $this->get(self::S . '/categories');
        $this->from(self::S . '/categories')->post(self::S . '/categories', ['name' => 'Page Cat'])
            ->assertRedirect(self::S . '/categories')->assertSessionHas('success', 'Category created.');
        $cat = Category::where('name', 'Page Cat')->sole();

        $this->from(self::S . '/categories')->post(self::S . '/categories', ['name' => 'Page Cat'])
            ->assertSessionHasErrors(['name' => 'This category already exists.']);
        $this->from(self::S . '/categories')->put(self::S . "/categories/{$cat->id}", ['name' => 'Renamed'])
            ->assertRedirect(self::S . '/categories')->assertSessionHas('success', 'Category updated.');
        $this->assertSame('Renamed', $cat->fresh()->name);
        $this->from(self::S . '/categories')->delete(self::S . "/categories/{$cat->id}")
            ->assertRedirect(self::S . '/categories')->assertSessionHas('success', 'Category deleted.');
        $this->assertNull(Category::find($cat->id));
    }
}

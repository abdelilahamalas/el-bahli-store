<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductSize;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\InventoryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class ConcurrenceStockTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private Category $category;
    private Product $product;
    private ProductSize $variantUnique;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();

        $this->admin = User::factory()->create([
            'email' => 'admin@elbahli.store',
            'is_admin' => true,
        ]);

        $this->category = Category::create([
            'name' => 'Vestes Homme',
            'slug' => 'vestes-homme',
            'is_active' => true,
            'sort_order' => 1,
        ]);

        $this->product = Product::create([
            'category_id' => $this->category->id,
            'name' => 'Veste Cuir Édition Limitée',
            'slug' => 'veste-cuir-edition-limitee',
            'price' => 899.00,
            'is_active' => true,
        ]);

        // Stock initial de EXACTEMENT 1 pièce
        $this->variantUnique = ProductSize::create([
            'product_id' => $this->product->id,
            'size' => 'L',
            'color' => 'Noir',
            'stock' => 1,
            'is_active' => true,
        ]);
    }

    /**
     * Deux commandes pour le dernier article :
     * La 1re confirmation réussit (stock -> 0),
     * La 2e confirmation échoue proprement avec 422 et message clair,
     * Le stock final reste strictement à 0 (jamais négatif).
     */
    public function test_concurrent_order_confirmation_prevents_negative_stock(): void
    {
        // Commande 1 (1 article)
        $order1 = Order::create([
            'reference' => 'CMD-CONCUR-001',
            'customer_name' => 'Client A',
            'customer_phone' => '0611111111',
            'city' => 'Casablanca',
            'address' => 'Maarif',
            'subtotal' => 899.00,
            'delivery_fee' => 0.00,
            'total' => 899.00,
            'status' => 'pending',
            'payment_method' => 'cod',
            'payment_status' => 'pending',
        ]);
        OrderItem::create([
            'order_id' => $order1->id,
            'product_id' => $this->product->id,
            'product_name' => $this->product->name,
            'size' => 'L',
            'couleur_copie' => 'Noir',
            'unit_price' => 899.00,
            'quantity' => 1,
            'line_total' => 899.00,
        ]);

        // Commande 2 (1 article)
        $order2 = Order::create([
            'reference' => 'CMD-CONCUR-002',
            'customer_name' => 'Client B',
            'customer_phone' => '0622222222',
            'city' => 'Rabat',
            'address' => 'Agdal',
            'subtotal' => 899.00,
            'delivery_fee' => 0.00,
            'total' => 899.00,
            'status' => 'pending',
            'payment_method' => 'cod',
            'payment_status' => 'pending',
        ]);
        OrderItem::create([
            'order_id' => $order2->id,
            'product_id' => $this->product->id,
            'product_name' => $this->product->name,
            'size' => 'L',
            'couleur_copie' => 'Noir',
            'unit_price' => 899.00,
            'quantity' => 1,
            'line_total' => 899.00,
        ]);

        // 1. L'administrateur confirme la commande 1 -> Doit RÉUSSIR
        $res1 = $this->actingAs($this->admin, 'sanctum')->patchJson("/api/v1/admin/orders/{$order1->id}/status", [
            'status' => 'confirmed',
        ]);
        $res1->assertStatus(200);

        // Vérification intermédiaire : le stock est tombé à 0
        $this->assertEquals(0, $this->variantUnique->fresh()->stock);
        $this->assertEquals('confirmed', $order1->fresh()->status->value);

        // 2. L'administrateur tente de confirmer la commande 2 -> Doit ÉCHOUER proprement
        $res2 = $this->actingAs($this->admin, 'sanctum')->patchJson("/api/v1/admin/orders/{$order2->id}/status", [
            'status' => 'confirmed',
        ]);

        $res2->assertStatus(422)
            ->assertJsonValidationErrors(['stock']);

        // Vérification de sécurité : le message en français est clair
        $errorMessage = $res2->json('errors.stock.0');
        $this->assertStringContainsString('Stock insuffisant', $errorMessage);
        $this->assertStringContainsString('stock disponible : 0', $errorMessage);

        // Le stock final reste STRICTEMENT à 0 (jamais négatif !)
        $this->assertEquals(0, $this->variantUnique->fresh()->stock);

        // La commande 2 reste en attente (pending)
        $this->assertEquals('pending', $order2->fresh()->status->value);
    }

    /**
     * Même jeton d'idempotence envoyé deux fois très vite -> une seule commande créée, seconde renvoie 409.
     */
    public function test_same_idempotency_token_creates_only_one_order(): void
    {
        $idempotencyToken = 'idem_rapid_fire_'.uniqid();

        $payload = [
            'customer_name' => 'Client Rapide',
            'customer_phone' => '0612345678',
            'city' => 'Casablanca',
            'address' => 'Boulevard d\'Anfa',
            'idempotency_token' => $idempotencyToken,
            'items' => [
                [
                    'product_id' => $this->product->id,
                    'size' => 'L',
                    'color' => 'Noir',
                    'quantity' => 1,
                ],
            ],
        ];

        // 1er envoi -> Succès 201 Created
        $res1 = $this->postJson('/api/v1/orders', $payload);
        $res1->assertStatus(201);

        $initialOrderCount = Order::where('reference', $res1->json('data.reference'))->count();
        $this->assertEquals(1, $initialOrderCount);

        // 2e envoi immédiat avec le MÊME jeton d'idempotence -> Rejet 409 Conflict
        $res2 = $this->postJson('/api/v1/orders', $payload);
        $res2->assertStatus(409)
            ->assertJson([
                'success' => false,
            ]);

        // Aucune commande supplémentaire n'a été insérée
        $this->assertEquals(1, Order::where('reference', $res1->json('data.reference'))->count());
    }

    /**
     * Correctif 1 (a & c) : Si POST /api/v1/orders échoue (ex. stock insuffisant 422),
     * aucune commande ni ligne orpheline n'est créée et le jeton d'idempotence est libéré
     * pour permettre un retry valide (201) avec le même token.
     */
    public function test_failed_order_releases_idempotency_token_and_leaves_no_orphans(): void
    {
        $idempotencyToken = 'idem_retry_after_fail_'.uniqid();

        // Tentative 1 : quantité 2 > stock disponible (1) -> 422
        $resFail = $this->postJson('/api/v1/orders', [
            'customer_name' => 'Client Retry',
            'customer_phone' => '0612345679',
            'city' => 'Casablanca',
            'address' => 'Anfa 10',
            'idempotency_token' => $idempotencyToken,
            'items' => [
                [
                    'product_id' => $this->product->id,
                    'size' => 'L',
                    'color' => 'Noir',
                    'quantity' => 2,
                ],
            ],
        ]);

        $resFail->assertStatus(422)
            ->assertJsonValidationErrors(['items']);

        // Aucune commande ni order_item orphelin après échec
        $this->assertSame(0, Order::count());
        $this->assertSame(0, OrderItem::count());

        // Tentative 2 (retry avec le MÊME token et quantité valide 1) -> 201 Created
        $resRetry = $this->postJson('/api/v1/orders', [
            'customer_name' => 'Client Retry',
            'customer_phone' => '0612345679',
            'city' => 'Casablanca',
            'address' => 'Anfa 10',
            'idempotency_token' => $idempotencyToken,
            'items' => [
                [
                    'product_id' => $this->product->id,
                    'size' => 'L',
                    'color' => 'Noir',
                    'quantity' => 1,
                ],
            ],
        ]);

        $resRetry->assertStatus(201);
        $this->assertSame(1, Order::count());
        $this->assertSame(1, OrderItem::count());

        // Une troisième soumission avec ce token désormais réussi reste bloquée (409)
        $resDup = $this->postJson('/api/v1/orders', [
            'customer_name' => 'Client Retry',
            'customer_phone' => '0612345679',
            'city' => 'Casablanca',
            'address' => 'Anfa 10',
            'idempotency_token' => $idempotencyToken,
            'items' => [
                [
                    'product_id' => $this->product->id,
                    'size' => 'L',
                    'color' => 'Noir',
                    'quantity' => 1,
                ],
            ],
        ]);

        $resDup->assertStatus(409);
        $this->assertSame(1, Order::count());
    }

    /**
     * Correctif 2 : Appels directs répétés de InventoryService::confirmOrderStock()
     * puis restoreOrderStock() sur la même commande = un seul décrément et un seul restock.
     */
    public function test_direct_inventory_service_confirm_and_restore_are_idempotent_under_row_lock(): void
    {
        $this->variantUnique->update(['stock' => 5]);

        $order = Order::create([
            'reference' => 'CMD-DIRECT-IDEM-001',
            'customer_name' => 'Client Direct',
            'customer_phone' => '0633333333',
            'city' => 'Rabat',
            'address' => 'Hassan 2',
            'status' => 'pending',
            'payment_method' => 'cod',
            'payment_status' => 'pending',
            'subtotal' => 899.00,
            'delivery_fee' => 0.00,
            'total' => 899.00,
        ]);

        OrderItem::create([
            'order_id' => $order->id,
            'product_id' => $this->product->id,
            'product_name' => $this->product->name,
            'size' => 'L',
            'couleur_copie' => 'Noir',
            'unit_price' => 899.00,
            'quantity' => 2,
            'line_total' => 1798.00,
        ]);

        /** @var InventoryService $inventoryService */
        $inventoryService = app(InventoryService::class);

        // Appel direct 2 fois à confirmOrderStock() -> 1 seul décrément (5 -> 3) et 1 seul mouvement
        $inventoryService->confirmOrderStock($order, $this->admin->id);
        $inventoryService->confirmOrderStock($order, $this->admin->id);

        $this->assertSame(3, $this->variantUnique->fresh()->stock);
        $this->assertSame(
            1,
            StockMovement::where('order_id', $order->id)
                ->where('type', StockMovement::TYPE_ORDER_CONFIRMATION)
                ->count()
        );

        // Appel direct 2 fois à restoreOrderStock() -> 1 seul restock (3 -> 5) et 1 seul mouvement
        $inventoryService->restoreOrderStock($order, $this->admin->id);
        $inventoryService->restoreOrderStock($order, $this->admin->id);

        $this->assertSame(5, $this->variantUnique->fresh()->stock);
        $this->assertSame(
            1,
            StockMovement::where('order_id', $order->id)
                ->where('type', StockMovement::TYPE_ORDER_CANCELLATION)
                ->count()
        );
    }
}

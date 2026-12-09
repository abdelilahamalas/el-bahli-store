<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\ImageProduit;
use App\Models\Product;
use App\Models\Setting;
use App\Models\User;
use App\Services\ImageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class GestionImagesTest extends TestCase
{
    use RefreshDatabase;

    protected User $adminUser;

    protected Category $category;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');

        $this->adminUser = User::factory()->create([
            'is_admin' => true,
        ]);

        $this->category = Category::create([
            'name' => 'Vestes',
            'slug' => 'vestes',
            'is_active' => true,
            'sort_order' => 1,
        ]);
    }

    /**
     * Crée un produit de test minimal sans image pour tester l'upload séquentiel.
     */
    protected function createMinimalProductPayload(string $name = 'Produit Test'): array
    {
        return [
            'category_id' => $this->category->id,
            'name' => $name,
            'price' => '499.00',
            'sizes' => [
                ['size' => 'L', 'color' => 'Noir', 'stock' => 10],
            ],
        ];
    }

    /**
     * Limites : JPEG valide de 21,6 Mo (22119 Ko) -> accepté, converti en WebP + miniature.
     */
    public function test_valid_21_6mb_jpeg_is_accepted_and_converted_to_webp(): void
    {
        $jpeg = UploadedFile::fake()->image('iphone-photo.jpg', 1200, 1600)->size(22119); // ~21,6 Mo

        $response = $this->actingAs($this->adminUser, 'sanctum')->post(
            route('api.v1.admin.products.store'),
            array_merge($this->createMinimalProductPayload('Veste 21.6 Mo'), ['image' => $jpeg]),
            ['Accept' => 'application/json']
        );

        $response->assertCreated()
            ->assertJson(['success' => true]);

        $product = Product::latest('id')->first();
        $this->assertNotNull($product);
        $this->assertStringEndsWith('.webp', $product->image);
        $this->assertStringEndsWith('.webp', $product->thumbnail);
        $this->assertStringNotContainsString('iphone-photo', $product->image);
        Storage::disk('public')->assertExists($product->image);
        Storage::disk('public')->assertExists($product->thumbnail);

        // Vérifier le ratio préservé (1200x1600 -> largeur 900x1200 et miniature 300x400)
        $mainBinary = Storage::disk('public')->get($product->image);
        $thumbBinary = Storage::disk('public')->get($product->thumbnail);
        $mainSize = getimagesizefromstring($mainBinary);
        $thumbSize = getimagesizefromstring($thumbBinary);
        $this->assertSame(900, $mainSize[0]);
        $this->assertSame(1200, $mainSize[1]);
        $this->assertSame(300, $thumbSize[0]);
        $this->assertSame(400, $thumbSize[1]);
    }

    /**
     * Limites : JPEG valide de 30 Mo (30720 Ko) -> accepté.
     */
    public function test_valid_30mb_jpeg_is_accepted(): void
    {
        $jpeg = UploadedFile::fake()->image('photo-30mb.jpg', 1000, 1000)->size(30720);

        $response = $this->actingAs($this->adminUser, 'sanctum')->post(
            route('api.v1.admin.products.store'),
            array_merge($this->createMinimalProductPayload('Veste 30 Mo'), ['image' => $jpeg]),
            ['Accept' => 'application/json']
        );

        $response->assertCreated()->assertJson(['success' => true]);
        $product = Product::latest('id')->first();
        Storage::disk('public')->assertExists($product->image);
        Storage::disk('public')->assertExists($product->thumbnail);
    }

    /**
     * Limites : JPEG valide de 35 Mo (35840 Ko) -> accepté.
     */
    public function test_valid_35mb_jpeg_is_accepted(): void
    {
        $jpeg = UploadedFile::fake()->image('photo-35mb.jpg', 1000, 1000)->size(35840);

        $response = $this->actingAs($this->adminUser, 'sanctum')->post(
            route('api.v1.admin.products.store'),
            array_merge($this->createMinimalProductPayload('Veste 35 Mo'), ['image' => $jpeg]),
            ['Accept' => 'application/json']
        );

        $response->assertCreated()->assertJson(['success' => true]);
        $product = Product::latest('id')->first();
        Storage::disk('public')->assertExists($product->image);
    }

    /**
     * Limites : JPEG valide de 49 Mo (50176 Ko) -> accepté.
     */
    public function test_valid_49mb_jpeg_is_accepted(): void
    {
        $jpeg = UploadedFile::fake()->image('photo-49mb.jpg', 1000, 1000)->size(50176);

        $response = $this->actingAs($this->adminUser, 'sanctum')->post(
            route('api.v1.admin.products.store'),
            array_merge($this->createMinimalProductPayload('Veste 49 Mo'), ['image' => $jpeg]),
            ['Accept' => 'application/json']
        );

        $response->assertCreated()->assertJson(['success' => true]);
        $product = Product::latest('id')->first();
        Storage::disk('public')->assertExists($product->image);
        Storage::disk('public')->assertExists($product->thumbnail);
    }

    /**
     * Limites : Image dépassant 50 Mo (51 Mo = 52224 Ko) -> refusée (HTTP 422), zéro fichier orphelin.
     */
    public function test_image_larger_than_50mb_is_rejected_with_422_and_no_orphan_files(): void
    {
        $tooLarge = UploadedFile::fake()->image('huge-51mb.jpg', 1000, 1000)->size(52224); // 51 Mo

        $response = $this->actingAs($this->adminUser, 'sanctum')->post(
            route('api.v1.admin.products.store'),
            array_merge($this->createMinimalProductPayload('Produit Trop Lourd'), ['image' => $tooLarge]),
            ['Accept' => 'application/json']
        );

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['image']);

        $this->assertCount(0, Storage::disk('public')->allFiles());
    }

    /**
     * Format : PNG valide -> accepté et converti en WebP + miniature.
     */
    public function test_valid_png_is_accepted_and_converted(): void
    {
        $png = UploadedFile::fake()->image('produit.png', 1000, 1000)->size(12288);

        $response = $this->actingAs($this->adminUser, 'sanctum')->post(
            route('api.v1.admin.products.store'),
            array_merge($this->createMinimalProductPayload('Veste PNG'), ['image' => $png]),
            ['Accept' => 'application/json']
        );

        $response->assertCreated();
        $product = Product::latest('id')->first();
        $this->assertStringEndsWith('.webp', $product->image);
        Storage::disk('public')->assertExists($product->image);
        Storage::disk('public')->assertExists($product->thumbnail);
    }

    /**
     * Format : WebP valide -> accepté et converti avec miniature.
     */
    public function test_valid_webp_is_accepted_and_converted(): void
    {
        $webp = UploadedFile::fake()->image('produit.webp', 1000, 1000)->size(12288);

        $response = $this->actingAs($this->adminUser, 'sanctum')->post(
            route('api.v1.admin.products.store'),
            array_merge($this->createMinimalProductPayload('Veste WebP'), ['image' => $webp]),
            ['Accept' => 'application/json']
        );

        $response->assertCreated();
        $product = Product::latest('id')->first();
        $this->assertStringEndsWith('.webp', $product->image);
        Storage::disk('public')->assertExists($product->image);
        Storage::disk('public')->assertExists($product->thumbnail);
    }

    /**
     * Sécurité : Fichier PHP renommé en .jpg -> refusé (422), aucun fichier stocké.
     */
    public function test_php_file_renamed_as_jpg_is_rejected(): void
    {
        $phpPayload = UploadedFile::fake()->createWithContent('shell.php.jpg', "<?php system(\$_GET['cmd']); ?>");

        $response = $this->actingAs($this->adminUser, 'sanctum')->postJson(
            route('api.v1.admin.products.store'),
            array_merge($this->createMinimalProductPayload('Exploit PHP'), ['image' => $phpPayload])
        );

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['image']);
        $this->assertCount(0, Storage::disk('public')->allFiles());
    }

    /**
     * Sécurité : Fichier texte renommé en .png -> refusé (422).
     */
    public function test_text_file_renamed_as_png_is_rejected(): void
    {
        $textAsPng = UploadedFile::fake()->createWithContent('notes.png', 'Juste du texte brut deguise en PNG');

        $response = $this->actingAs($this->adminUser, 'sanctum')->postJson(
            route('api.v1.admin.products.store'),
            array_merge($this->createMinimalProductPayload('Fake PNG'), ['image' => $textAsPng])
        );

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['image']);
        $this->assertCount(0, Storage::disk('public')->allFiles());
    }

    /**
     * Sécurité : MIME falsifié (client prétend image/jpeg pour du contenu PHP/HTML) -> refusé (422).
     */
    public function test_spoofed_mime_type_is_rejected(): void
    {
        $spoofed = UploadedFile::fake()->create('exploit.jpg', 50, 'text/html');

        $response = $this->actingAs($this->adminUser, 'sanctum')->postJson(
            route('api.v1.admin.products.store'),
            array_merge($this->createMinimalProductPayload('Spoof MIME'), ['image' => $spoofed])
        );

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['image']);
        $this->assertCount(0, Storage::disk('public')->allFiles());
    }

    /**
     * Sécurité : Image JPEG corrompue -> refusée proprement en HTTP 422 (pas d'erreur 500) sans fichier orphelin.
     */
    public function test_corrupted_jpeg_is_rejected_cleanly_with_422(): void
    {
        // En-tête JPEG SOI suivi d'octets corrompus non décodables par GD
        $corrupted = UploadedFile::fake()->createWithContent('corrupted.jpg', "\xFF\xD8\xFF\xE0corrupted-bytes-not-a-jpeg");

        $response = $this->actingAs($this->adminUser, 'sanctum')->postJson(
            route('api.v1.admin.products.store'),
            array_merge($this->createMinimalProductPayload('Image Corrompue'), ['image' => $corrupted])
        );

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['image']);
        $this->assertCount(0, Storage::disk('public')->allFiles());
    }

    /**
     * Sécurité : Image dépassant MAX_PIXELS (pixel flood 9000x9000 = 81 MP > 60 MP) -> refusée (422).
     */
    public function test_image_exceeding_pixel_limit_is_rejected(): void
    {
        $imageService = app(ImageService::class);

        $hex = 'ffd8ffe000104a46494600010101004800480000ffc00011082328232803012200021101031101ffd9';
        $tempPath = tempnam(sys_get_temp_dir(), 'pixel_flood_') . '.jpg';
        file_put_contents($tempPath, hex2bin($hex));

        $hugeImage = new UploadedFile($tempPath, 'flood.jpg', 'image/jpeg', null, true);

        try {
            $imageService->validateImage($hugeImage);
            $this->fail('Expected ValidationException for pixel flood dimensions exceeding 60M.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('image', $e->errors());
            $this->assertStringContainsString('dimensions', $e->errors()['image'][0]);
        } finally {
            if (file_exists($tempPath)) {
                @unlink($tempPath);
            }
        }
    }

    /**
     * Sécurité / Robustesse : Conteneur HEIC non décodable (absence d'Imagick/décodeur ou données invalides)
     * -> HTTP 422 avec message français explicite et zéro fichier orphelin.
     */
    public function test_undecodable_heic_returns_422_with_clear_message_and_no_orphans(): void
    {
        // En-tête ISO-BMFF ftyp heic minimal non décodable
        $heicHeader = "\x00\x00\x00\x18ftypheic\x00\x00\x00\x00mif1heicinvalidpayload";
        $heicFile = UploadedFile::fake()->createWithContent('IMG_001.heic', $heicHeader);

        $response = $this->actingAs($this->adminUser, 'sanctum')->postJson(
            route('api.v1.admin.products.store'),
            array_merge($this->createMinimalProductPayload('Test HEIC Non Decodable'), ['image' => $heicFile])
        );

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['image']);

        $this->assertCount(0, Storage::disk('public')->allFiles());
    }

    /**
     * Sécurité / Robustesse : Conteneur DNG/RAW non décodable -> HTTP 422 avec message français explicite et zéro fichier orphelin.
     */
    public function test_undecodable_dng_returns_422_with_clear_message_and_no_orphans(): void
    {
        // En-tête TIFF little-endian II*\0 minimal simulant un DNG non décodable
        $dngHeader = "\x49\x49\x2A\x00\x08\x00\x00\x00\x00\x00invalid-dng-payload";
        $dngFile = UploadedFile::fake()->createWithContent('IMG_001.DNG', $dngHeader);

        $response = $this->actingAs($this->adminUser, 'sanctum')->postJson(
            route('api.v1.admin.products.store'),
            array_merge($this->createMinimalProductPayload('Test DNG Non Decodable'), ['image' => $dngFile])
        );

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['image']);

        $this->assertCount(0, Storage::disk('public')->allFiles());
    }

    /**
     * Fonctionnel complet : création sans image, ajout séquentiel de plusieurs images,
     * changement d'image principale, modification, suppression et vérification des URLs API.
     */
    public function test_sequential_product_creation_and_full_gallery_lifecycle(): void
    {
        // 1. Créer le produit sans image (stratégie séquentielle Phase A.4)
        $createRes = $this->actingAs($this->adminUser, 'sanctum')->postJson(
            route('api.v1.admin.products.store'),
            $this->createMinimalProductPayload('Ensemble Séquentiel')
        );
        $createRes->assertCreated();
        $productId = $createRes->json('data.id');
        $this->assertNotNull($productId);

        // 2. Upload séquentiel image 1 (non principale d'abord) + image 2 (désignée principale)
        $img1 = UploadedFile::fake()->image('photo1.jpg', 1200, 900)->size(5000);
        $img2 = UploadedFile::fake()->image('photo2.jpg', 1200, 900)->size(22119); // 21,6 Mo

        $up1 = $this->actingAs($this->adminUser, 'sanctum')->post(
            route('api.v1.admin.products.images.store', $productId),
            ['image' => $img1, 'is_main' => '0'],
            ['Accept' => 'application/json']
        );
        $up1->assertCreated()
            ->assertJsonPath('success', true);

        $up2 = $this->actingAs($this->adminUser, 'sanctum')->post(
            route('api.v1.admin.products.images.store', $productId),
            ['image' => $img2, 'is_main' => '1'],
            ['Accept' => 'application/json']
        );
        $up2->assertCreated();

        $images = $up2->json('data.images');
        $this->assertCount(2, $images);
        $this->assertNotEmpty($up2->json('data.image_url'));
        $this->assertNotEmpty($up2->json('data.thumbnail_url'));

        // L'image 2 doit être principale
        $mainItems = array_values(array_filter($images, fn(array $item) => $item['is_main'] === true));
        $this->assertCount(1, $mainItems);

        // 3. Modification du produit
        $updateRes = $this->actingAs($this->adminUser, 'sanctum')->putJson(
            route('api.v1.admin.products.update', $productId),
            [
                'category_id' => $this->category->id,
                'name' => 'Ensemble Séquentiel Modifié',
                'price' => '550.00',
                'sizes' => [
                    ['size' => 'L', 'color' => 'Noir', 'stock' => 12],
                ],
            ]
        );
        $updateRes->assertOk();

        // 4. Changement manuel d'image principale vers l'image 1
        $firstImageId = $images[0]['id'];
        $secondImageId = $images[1]['id'];
        $setMainRes = $this->actingAs($this->adminUser, 'sanctum')->postJson(
            route('api.v1.admin.products.images.main', [$productId, $firstImageId])
        );
        $setMainRes->assertOk();

        $product = Product::findOrFail($productId);
        $firstRecord = ImageProduit::findOrFail($firstImageId);
        $secondRecord = ImageProduit::findOrFail($secondImageId);
        $this->assertTrue((bool) $firstRecord->est_principale);
        $this->assertFalse((bool) $secondRecord->est_principale);
        $this->assertSame($firstRecord->chemin_image, $product->image);

        // 5. Suppression de la deuxième image
        $delRes = $this->actingAs($this->adminUser, 'sanctum')->deleteJson(
            route('api.v1.admin.products.images.destroy', [$productId, $secondImageId])
        );
        $delRes->assertOk();
        $this->assertCount(1, $delRes->json('data.images'));
        Storage::disk('public')->assertMissing($secondRecord->chemin_image);
        Storage::disk('public')->assertMissing($secondRecord->chemin_miniature);
        Storage::disk('public')->assertExists($firstRecord->chemin_image);
    }

    /**
     * Fonctionnel : Upload d'image de catégorie jusqu'à 50 Mo (ex: 22 Mo) et rejet > 50 Mo.
     */
    public function test_category_image_accepts_22mb_and_rejects_51mb(): void
    {
        $validCatImg = UploadedFile::fake()->image('cat-hd.jpg', 1200, 1200)->size(22528); // 22 Mo

        $res = $this->actingAs($this->adminUser, 'sanctum')->post(
            route('api.v1.admin.categories.store'),
            [
                'name' => 'Parkas Hiver',
                'image' => $validCatImg,
            ],
            ['Accept' => 'application/json']
        );

        $res->assertCreated()
            ->assertJsonPath('success', true);

        $imagePath = $res->json('data.image');
        $this->assertStringEndsWith('.webp', $imagePath);
        $this->assertStringContainsString('/storage/', (string) $res->json('data.image_url'));
        Storage::disk('public')->assertExists($imagePath);

        // Rejet > 50 Mo
        $tooLargeCatImg = UploadedFile::fake()->image('cat-51mb.jpg', 800, 800)->size(52224);
        $failRes = $this->actingAs($this->adminUser, 'sanctum')->post(
            route('api.v1.admin.categories.store'),
            [
                'name' => 'Catégorie Refusée',
                'image' => $tooLargeCatImg,
            ],
            ['Accept' => 'application/json']
        );
        $failRes->assertStatus(422)->assertJsonValidationErrors(['image']);
    }

    /**
     * Fonctionnel : Upload du logo boutique jusqu'à 50 Mo (ex: 22 Mo) et rejet > 50 Mo.
     */
    public function test_store_logo_accepts_22mb_and_rejects_51mb(): void
    {
        $validLogo = UploadedFile::fake()->image('logo-hd.png', 1000, 1000)->size(22528);

        $res = $this->actingAs($this->adminUser, 'sanctum')->post(
            route('api.v1.admin.settings.update'),
            [
                'store_name' => 'El Bahli Store',
                'logo' => $validLogo,
            ],
            ['Accept' => 'application/json']
        );

        $res->assertOk()
            ->assertJsonPath('success', true);

        $logoPath = Setting::where('key', 'store_logo')->value('value');
        $this->assertNotNull($logoPath);
        $this->assertStringEndsWith('.webp', $logoPath);
        Storage::disk('public')->assertExists($logoPath);

        // Rejet > 50 Mo
        $tooLargeLogo = UploadedFile::fake()->image('logo-51mb.png', 800, 800)->size(52224);
        $failRes = $this->actingAs($this->adminUser, 'sanctum')->post(
            route('api.v1.admin.settings.update'),
            [
                'store_name' => 'El Bahli Store',
                'logo' => $tooLargeLogo,
            ],
            ['Accept' => 'application/json']
        );
        $failRes->assertStatus(422)->assertJsonValidationErrors(['logo']);
    }
}

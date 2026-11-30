<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\ImageProduit;
use App\Models\Product;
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
     * Cas 1 : Image JPEG valide de 12 Mo -> acceptée.
     */
    public function test_valid_12mb_jpeg_is_accepted(): void
    {
        $largeJpeg = UploadedFile::fake()->image('produit-hd.jpg', 1200, 1200)->size(12288); // 12 Mo

        $response = $this->actingAs($this->adminUser, 'sanctum')->post(route('api.v1.admin.products.store'), [
            'category_id' => $this->category->id,
            'name' => 'Veste Cuir HD JPEG',
            'price' => '899.00',
            'image' => $largeJpeg,
            'sizes' => [
                ['size' => 'L', 'stock' => 10],
            ],
        ], ['Accept' => 'application/json']);

        $response->assertCreated()
            ->assertJson(['success' => true]);

        $product = Product::latest()->first();
        $this->assertNotNull($product);
        $this->assertStringEndsWith('.webp', $product->image);
        $this->assertStringEndsWith('.webp', $product->thumbnail);
        Storage::disk('public')->assertExists($product->image);
        Storage::disk('public')->assertExists($product->thumbnail);
    }

    /**
     * Cas 2 : Image PNG valide de 12 Mo -> acceptée.
     */
    public function test_valid_12mb_png_is_accepted(): void
    {
        $largePng = UploadedFile::fake()->image('produit-hd.png', 1000, 1000)->size(12288); // 12 Mo

        $response = $this->actingAs($this->adminUser, 'sanctum')->post(route('api.v1.admin.products.store'), [
            'category_id' => $this->category->id,
            'name' => 'Veste Cuir HD PNG',
            'price' => '950.00',
            'image' => $largePng,
            'sizes' => [
                ['size' => 'M', 'stock' => 5],
            ],
        ], ['Accept' => 'application/json']);

        $response->assertCreated()
            ->assertJson(['success' => true]);

        $product = Product::latest()->first();
        $this->assertNotNull($product);
        Storage::disk('public')->assertExists($product->image);
    }

    /**
     * Cas 3 : Image WebP valide de 12 Mo -> acceptée.
     */
    public function test_valid_12mb_webp_is_accepted(): void
    {
        $largeWebp = UploadedFile::fake()->image('produit-hd.webp', 1000, 1000)->size(12288); // 12 Mo

        $response = $this->actingAs($this->adminUser, 'sanctum')->post(route('api.v1.admin.products.store'), [
            'category_id' => $this->category->id,
            'name' => 'Veste Cuir HD WebP',
            'price' => '990.00',
            'image' => $largeWebp,
            'sizes' => [
                ['size' => 'XL', 'stock' => 8],
            ],
        ], ['Accept' => 'application/json']);

        $response->assertCreated()
            ->assertJson(['success' => true]);

        $product = Product::latest()->first();
        $this->assertNotNull($product);
        Storage::disk('public')->assertExists($product->image);
    }

    /**
     * Cas 4 : Image valide de 16 Mo -> refusée (dépasse 15 Mo / 15360 Ko).
     */
    public function test_valid_image_of_16mb_is_rejected(): void
    {
        $tooLargeImage = UploadedFile::fake()->image('huge-16mb.jpg', 1200, 1200)->size(16384); // 16 Mo

        $response = $this->actingAs($this->adminUser, 'sanctum')->post(route('api.v1.admin.products.store'), [
            'category_id' => $this->category->id,
            'name' => 'Veste Cuir Trop Lourde',
            'price' => '100.00',
            'image' => $tooLargeImage,
            'sizes' => [
                ['size' => 'M', 'stock' => 10],
            ],
        ], ['Accept' => 'application/json']);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['image']);
    }

    /**
     * Cas 5 : Fichier PHP renommé en .jpg -> refusé.
     */
    public function test_php_file_renamed_as_jpg_is_rejected(): void
    {
        $fakeFile = UploadedFile::fake()->create('shell.php.jpg', 50, 'application/x-php');

        $response = $this->actingAs($this->adminUser, 'sanctum')->postJson(route('api.v1.admin.products.store'), [
            'category_id' => $this->category->id,
            'name' => 'Produit Exploit PHP',
            'price' => '100.00',
            'image' => $fakeFile,
            'sizes' => [
                ['size' => 'M', 'stock' => 10],
            ],
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['image']);
    }

    /**
     * Cas 6 : Image dont le contenu MIME ne correspond pas à son extension -> refusée.
     */
    public function test_mismatch_mime_content_is_rejected(): void
    {
        // Fichier texte déguisé en image avec extension .jpg mais contenu non-image
        $mismatchFile = UploadedFile::fake()->createWithContent('fake.jpg', 'Not an image, plain text content');

        $response = $this->actingAs($this->adminUser, 'sanctum')->postJson(route('api.v1.admin.products.store'), [
            'category_id' => $this->category->id,
            'name' => 'Produit Fake MIME',
            'price' => '100.00',
            'image' => $mismatchFile,
            'sizes' => [
                ['size' => 'M', 'stock' => 10],
            ],
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['image']);
    }

    /**
     * Cas 7 : Image dépassant la limite de pixels (pixel flood attack > 60 millions de pixels) -> refusée.
     */
    public function test_image_exceeding_pixel_limit_is_rejected(): void
    {
        $imageService = app(ImageService::class);

        // Header JPEG 9000x9000 (0x2328 x 0x2328 = 81M pixels > 60M limit)
        $hex = 'ffd8ffe000104a46494600010101004800480000ffc00011082328232803012200021101031101ffd9';
        $tempPath = tempnam(sys_get_temp_dir(), 'pixel_flood_').'.jpg';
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
     * Cas 8 : Image valide de taille inférieure à 15 Mo -> traitement WebP et miniature toujours fonctionnels.
     */
    public function test_valid_image_under_15mb_creates_webp_and_thumbnail(): void
    {
        $image = UploadedFile::fake()->image('photo-5mb.png', 1500, 1500)->size(5120); // 5 Mo

        $response = $this->actingAs($this->adminUser, 'sanctum')->post(route('api.v1.admin.products.store'), [
            'category_id' => $this->category->id,
            'name' => 'Veste Cuir 5Mo',
            'price' => '450.00',
            'image' => $image,
            'sizes' => [
                ['size' => 'S', 'stock' => 15],
            ],
        ], ['Accept' => 'application/json']);

        $response->assertCreated()
            ->assertJson(['success' => true]);

        /** @var Product $product */
        $product = Product::latest()->first();
        $this->assertNotNull($product);

        $this->assertStringEndsWith('.webp', $product->image);
        $this->assertStringEndsWith('.webp', $product->thumbnail);
        $this->assertStringNotContainsString('photo-5mb', $product->image);

        Storage::disk('public')->assertExists($product->image);
        Storage::disk('public')->assertExists($product->thumbnail);
    }

    /**
     * Cas 9 : Vérification que les images existantes ne sont pas affectées lors de l'ajout en galerie.
     */
    public function test_existing_images_are_not_affected(): void
    {
        $mainImage = UploadedFile::fake()->image('main.jpg', 800, 800)->size(4000);

        $productResponse = $this->actingAs($this->adminUser, 'sanctum')->post(route('api.v1.admin.products.store'), [
            'category_id' => $this->category->id,
            'name' => 'Produit Galerie',
            'price' => '250.00',
            'image' => $mainImage,
            'sizes' => [
                ['size' => 'M', 'stock' => 10],
            ],
        ], ['Accept' => 'application/json']);

        $productResponse->assertCreated();
        $product = Product::latest()->first();
        $initialImagePath = $product->image;
        $initialThumbPath = $product->thumbnail;

        // Ajouter une deuxième image de 12 Mo dans la galerie
        $galleryImage = UploadedFile::fake()->image('gallery-12mb.jpg', 1200, 1200)->size(12288);

        $galleryResponse = $this->actingAs($this->adminUser, 'sanctum')->post(
            route('api.v1.admin.products.images.store', $product),
            ['image' => $galleryImage],
            ['Accept' => 'application/json']
        );

        $galleryResponse->assertCreated();

        $product->refresh();
        // L'image principale initiale reste intacte
        $this->assertSame($initialImagePath, $product->image);
        $this->assertSame($initialThumbPath, $product->thumbnail);
        Storage::disk('public')->assertExists($initialImagePath);
        Storage::disk('public')->assertExists($initialThumbPath);

        // La deuxième image existe aussi dans la galerie
        $this->assertCount(2, $product->images);
    }
}

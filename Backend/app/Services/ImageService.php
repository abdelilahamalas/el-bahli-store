<?php

namespace App\Services;

use App\Models\ImageProduit;
use App\Models\Product;
use Closure;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Intervention\Image\Drivers\Imagick\Driver as ImagickDriver;
use Intervention\Image\Encoders\WebpEncoder;
use Intervention\Image\ImageManager;
use Intervention\Image\Interfaces\ImageInterface;
use Intervention\Image\Laravel\Facades\Image;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Throwable;

class ImageService
{
    private const MAX_SIZE_BYTES = 52428800; // 50 Mo (50 * 1024 * 1024)

    public const MAX_SIZE_KB = 51200; // 50 Mo en Ko pour les règles Laravel max:51200

    public const MAX_PIXELS = 60000000; // 60 millions de pixels max (protection pixel flood)

    public const GD_MIME_TYPES = [
        'image/jpeg',
        'image/jpg',
        'image/pjpeg',
        'image/x-jpeg',
        'image/png',
        'image/x-png',
        'image/webp',
        'image/x-webp',
    ];

    public const HEIF_MIME_TYPES = [
        'image/heic',
        'image/x-heic',
        'image/heif',
        'image/heic-sequence',
        'image/heif-sequence',
    ];

    public const DNG_MIME_TYPES = [
        'image/x-adobe-dng',
        'image/dng',
    ];

    public const FORBIDDEN_EXTENSIONS = [
        'php',
        'php3',
        'php4',
        'php5',
        'php7',
        'php8',
        'phtml',
        'phar',
        'inc',
        'cgi',
        'pl',
        'py',
        'sh',
        'bash',
        'exe',
        'bat',
        'cmd',
        'js',
        'mjs',
        'html',
        'htm',
        'svg',
        'svgz',
    ];

    /**
     * Retourne la taille maximale autorisée en octets (50 Mo).
     */
    public static function maxSizeBytes(): int
    {
        return self::MAX_SIZE_BYTES;
    }

    /**
     * Règles de validation Laravel partagées pour tout upload d'image (50 Mo, contenu réel).
     *
     * @return array<int, string|Closure>
     */
    public static function laravelValidationRules(bool $required = false): array
    {
        return [
            $required ? 'required' : 'nullable',
            'file',
            'max:' . self::MAX_SIZE_KB,
            function (string $attribute, mixed $value, Closure $fail): void {
                if (!$value instanceof UploadedFile) {
                    return;
                }

                try {
                    app(self::class)->validateImage($value);
                } catch (ValidationException $e) {
                    $messages = $e->errors()['image'] ?? ["Le fichier image est invalide."];
                    $fail($messages[0]);
                }
            },
        ];
    }

    /**
     * Messages d'erreur Laravel partagés pour tout upload d'image.
     *
     * @return array<string, string>
     */
    public static function laravelValidationMessages(string $attribute = 'image', string $label = "L'image"): array
    {
        return [
            "{$attribute}.required" => "{$label} est obligatoire.",
            "{$attribute}.file" => 'Le fichier téléversé est invalide.',
            "{$attribute}.max" => "{$label} ne doit pas dépasser 50 Mo.",
        ];
    }

    /**
     * Store and process a product image, generating 900px main WebP and 300px thumbnail
     * from a single image decode to minimize RAM usage.
     *
     * @return array{image: string, thumbnail: string}
     *
     * @throws ValidationException
     */
    public function processImage(UploadedFile $file): array
    {
        $category = $this->validateImage($file);

        $uuid = Str::uuid()->toString();
        $mainRelativePath = "products/{$uuid}.webp";
        $thumbRelativePath = "products/thumbnails/{$uuid}.webp";

        $encoder = new WebpEncoder(quality: 85, strip: true);
        $sourcePath = $file->getPathname();

        if (!$sourcePath || !is_readable($sourcePath)) {
            throw ValidationException::withMessages([
                'image' => 'Le fichier téléchargé est inaccessible ou invalide.',
            ]);
        }

        $image = null;
        $encodedMain = null;
        $encodedThumb = null;

        try {
            $image = $this->decodeSingleImage($sourcePath, $category);

            // Second garde-fou anti-pixel-flood après décodage réel
            if (($image->width() * $image->height()) > self::MAX_PIXELS) {
                throw ValidationException::withMessages([
                    'image' => "Les dimensions de l'image sont trop élevées (maximum 60 millions de pixels).",
                ]);
            }

            // 1. Version principale 900px
            $image->scaleDown(width: 900);
            $encodedMain = (string) $image->encode($encoder);

            // 2. Miniature 300px réutilisant l'image déjà réduite en mémoire (un seul décodage source)
            $image->scaleDown(width: 300);
            $encodedThumb = (string) $image->encode($encoder);
        } catch (ValidationException $e) {
            throw $e;
        } catch (Throwable) {
            throw ValidationException::withMessages([
                'image' => $this->unsupportedDecodeMessage($category),
            ]);
        } finally {
            $this->releaseImageResources($image);
            unset($image);
        }

        try {
            Storage::disk('public')->put($mainRelativePath, $encodedMain);
            Storage::disk('public')->put($thumbRelativePath, $encodedThumb);
        } catch (Throwable $e) {
            $this->deleteFile($mainRelativePath);
            $this->deleteFile($thumbRelativePath);
            throw $e;
        } finally {
            unset($encodedMain, $encodedThumb);
        }

        return [
            'image' => $mainRelativePath,
            'thumbnail' => $thumbRelativePath,
        ];
    }

    /**
     * Add an image to a product's gallery.
     */
    public function addImageToProduct(
        Product $product,
        UploadedFile $file,
        bool $isMain = false,
        ?int $sortOrder = null,
        ?string $alt = null
    ): ImageProduit {
        $paths = $this->processImage($file);

        try {
            return DB::transaction(function () use ($product, $paths, $isMain, $sortOrder, $alt) {
                $hasExistingImages = ImageProduit::where('produit_id', $product->id)->exists();

                // If it's the very first image or explicitly marked main, make it main
                $shouldBeMain = $isMain || !$hasExistingImages;

                if ($shouldBeMain) {
                    ImageProduit::where('produit_id', $product->id)->update(['est_principale' => false]);
                }

                if ($sortOrder === null) {
                    $maxOrder = (int) ImageProduit::where('produit_id', $product->id)->max('ordre_affichage');
                    $sortOrder = $maxOrder + 1;
                }

                $imageProduit = ImageProduit::create([
                    'produit_id' => $product->id,
                    'chemin_image' => $paths['image'],
                    'chemin_miniature' => $paths['thumbnail'],
                    'est_principale' => $shouldBeMain,
                    'ordre_affichage' => $sortOrder,
                    'texte_alternatif' => $alt ?: $product->name,
                ]);

                // Sync legacy product columns for backward compatibility
                if ($shouldBeMain) {
                    $product->update([
                        'image' => $paths['image'],
                        'thumbnail' => $paths['thumbnail'],
                    ]);
                }

                return $imageProduit;
            });
        } catch (Throwable $e) {
            // Nettoyage des fichiers si la transaction BDD échoue pour éviter tout fichier orphelin
            $this->deleteProductImage($paths['image'], $paths['thumbnail']);
            throw $e;
        }
    }

    /**
     * Add multiple images to a product's gallery.
     *
     * @param  array<int, UploadedFile>  $files
     * @return Collection<int, ImageProduit>
     */
    public function addMultipleImagesToProduct(Product $product, array $files): Collection
    {
        $created = collect();
        $hasMain = ImageProduit::where('produit_id', $product->id)->where('est_principale', true)->exists();

        foreach ($files as $index => $file) {
            $isMain = (!$hasMain && $index === 0);
            $imageProduit = $this->addImageToProduct($product, $file, $isMain);
            $created->push($imageProduit);
            if ($isMain) {
                $hasMain = true;
            }
        }

        return $created;
    }

    /**
     * Set an image as the main image of a product.
     *
     * @throws AccessDeniedHttpException
     */
    public function setMainImage(Product $product, ImageProduit|int $imageId): ImageProduit
    {
        /** @var ImageProduit $image */
        $image = $imageId instanceof ImageProduit ? $imageId : ImageProduit::findOrFail($imageId);

        // Anti-IDOR check
        if ((int) $image->produit_id !== (int) $product->id) {
            throw new AccessDeniedHttpException("Cette image n'appartient pas au produit spécifié.");
        }

        return DB::transaction(function () use ($product, $image) {
            ImageProduit::where('produit_id', $product->id)->update(['est_principale' => false]);

            $image->update(['est_principale' => true]);

            $product->update([
                'image' => $image->chemin_image,
                'thumbnail' => $image->chemin_miniature,
            ]);

            return $image;
        });
    }

    /**
     * Reorder images for a product.
     *
     * @param  array<int, array{id: int, ordre_affichage?: int, sort_order?: int}>  $imageOrders
     *
     * @throws AccessDeniedHttpException
     */
    public function reorderImages(Product $product, array $imageOrders): void
    {
        DB::transaction(function () use ($product, $imageOrders) {
            foreach ($imageOrders as $orderData) {
                $image = ImageProduit::findOrFail($orderData['id']);

                if ((int) $image->produit_id !== (int) $product->id) {
                    throw new AccessDeniedHttpException("L'image #{$orderData['id']} n'appartient pas au produit spécifié.");
                }

                $sortOrder = $orderData['sort_order'] ?? $orderData['ordre_affichage'] ?? 0;
                $image->update(['ordre_affichage' => (int) $sortOrder]);
            }
        });
    }

    /**
     * Replace an existing image file with a new one.
     *
     * @throws AccessDeniedHttpException
     */
    public function replaceProductImage(Product $product, int $imageId, UploadedFile $newFile, ?string $newAlt = null): ImageProduit
    {
        /** @var ImageProduit $image */
        $image = ImageProduit::findOrFail($imageId);

        if ((int) $image->produit_id !== (int) $product->id) {
            throw new AccessDeniedHttpException("Cette image n'appartient pas au produit spécifié.");
        }

        $oldImage = $image->chemin_image;
        $oldThumb = $image->chemin_miniature;

        $newPaths = $this->processImage($newFile);

        try {
            DB::transaction(function () use ($product, $image, $newPaths, $newAlt) {
                $image->update([
                    'chemin_image' => $newPaths['image'],
                    'chemin_miniature' => $newPaths['thumbnail'],
                    'texte_alternatif' => $newAlt ?? $image->texte_alternatif,
                ]);

                if ($image->est_principale) {
                    $product->update([
                        'image' => $newPaths['image'],
                        'thumbnail' => $newPaths['thumbnail'],
                    ]);
                }
            });
        } catch (Throwable $e) {
            $this->deleteProductImage($newPaths['image'], $newPaths['thumbnail']);
            throw $e;
        }

        // Safely delete old physical files after DB transaction commit
        $this->deleteFile($oldImage);
        $this->deleteFile($oldThumb);

        return $image;
    }

    /**
     * Delete an image from a product's gallery.
     * If the deleted image was the main one, deterministically select the next main image.
     *
     * @throws AccessDeniedHttpException
     */
    public function deleteImageFromProduct(Product $product, ImageProduit|int $imageId): void
    {
        /** @var ImageProduit $image */
        $image = $imageId instanceof ImageProduit ? $imageId : ImageProduit::findOrFail($imageId);

        if ((int) $image->produit_id !== (int) $product->id) {
            throw new AccessDeniedHttpException("Cette image n'appartient pas au produit spécifié.");
        }

        $wasMain = (bool) $image->est_principale;
        $oldImage = $image->chemin_image;
        $oldThumb = $image->chemin_miniature;

        DB::transaction(function () use ($product, $image, $wasMain) {
            $image->delete();

            if ($wasMain) {
                // Select next image deterministically: lowest ordre_affichage, then lowest id
                $nextMain = ImageProduit::where('produit_id', $product->id)
                    ->orderBy('ordre_affichage', 'asc')
                    ->orderBy('id', 'asc')
                    ->first();

                if ($nextMain) {
                    $nextMain->update(['est_principale' => true]);
                    $product->update([
                        'image' => $nextMain->chemin_image,
                        'thumbnail' => $nextMain->chemin_miniature,
                    ]);
                } else {
                    $product->update([
                        'image' => null,
                        'thumbnail' => null,
                    ]);
                }
            }
        });

        // Clean up physical files after successful DB transaction
        $this->deleteFile($oldImage);
        $this->deleteFile($oldThumb);
    }

    /**
     * Delete image alias.
     */
    public function deleteImage(ImageProduit|int $image): void
    {
        /** @var ImageProduit $imageModel */
        $imageModel = $image instanceof ImageProduit ? $image : ImageProduit::findOrFail($image);
        $this->deleteImageFromProduct($imageModel->product, $imageModel);
    }

    /**
     * Backward-compatible helper for legacy single upload calls.
     *
     * @return array{image: string, thumbnail: string}
     */
    public function storeProductImage(UploadedFile $file): array
    {
        return $this->processImage($file);
    }

    /**
     * Store category image, converting to WebP with 800px width limit.
     */
    public function storeCategoryImage(UploadedFile $file): string
    {
        return $this->processSingleScaledImage($file, 'categories', 800, 85);
    }

    /**
     * Store store logo, converting to WebP with 500px width limit.
     */
    public function storeStoreLogo(UploadedFile $file): string
    {
        return $this->processSingleScaledImage($file, 'store', 500, 90, 'logo_');
    }

    /**
     * Delete files from public storage safely.
     */
    public function deleteFile(?string $path): void
    {
        if ($path && Storage::disk('public')->exists($path)) {
            Storage::disk('public')->delete($path);
        }
    }

    /**
     * Delete both main image and thumbnail of a product.
     */
    public function deleteProductImage(?string $mainPath, ?string $thumbPath): void
    {
        $this->deleteFile($mainPath);
        $this->deleteFile($thumbPath);
    }

    /**
     * Validate the uploaded file: checks upload integrity, extension safety, size,
     * real MIME/magic bytes, decoder availability, and pixel-flood limits.
     *
     * @return 'gd'|'heif'|'dng' Detected decoder category
     *
     * @throws ValidationException
     */
    public function validateImage(UploadedFile $file): string
    {
        if (!$file->isValid()) {
            throw ValidationException::withMessages([
                'image' => 'Le fichier téléchargé est corrompu ou invalide.',
            ]);
        }

        // Bloquer strictement toute extension exécutable ou dangereuse (même si déguisée)
        $clientExt = strtolower(trim($file->getClientOriginalExtension()));
        if ($clientExt !== '' && in_array($clientExt, self::FORBIDDEN_EXTENSIONS, true)) {
            throw ValidationException::withMessages([
                'image' => "Format d'image non supporté. Formats acceptés : JPEG, PNG, WebP, HEIC, HEIF, DNG.",
            ]);
        }

        $size = $file->getSize();
        if ($size === false || $size <= 0) {
            throw ValidationException::withMessages([
                'image' => 'Le fichier téléchargé est vide ou invalide.',
            ]);
        }

        if ($size > self::MAX_SIZE_BYTES) {
            throw ValidationException::withMessages([
                'image' => "L'image ne doit pas dépasser 50 Mo.",
            ]);
        }

        $path = $file->getPathname();
        if (!$path || !is_readable($path)) {
            throw ValidationException::withMessages([
                'image' => 'Le fichier téléchargé est inaccessible ou invalide.',
            ]);
        }

        $realMime = strtolower((string) $file->getMimeType());
        $category = $this->resolveFormatCategory($path, $realMime, $clientExt);

        if ($category === null) {
            throw ValidationException::withMessages([
                'image' => "Format d'image non supporté. Formats acceptés : JPEG, PNG, WebP, HEIC, HEIF, DNG.",
            ]);
        }

        if ($category === 'gd') {
            $this->validateGdImageHeaders($path);
        } else {
            $this->validateImagickHeaders($path, $category);
        }

        return $category;
    }

    /**
     * Shared pipeline for single-output scaled WebP images (categories and store logo).
     */
    protected function processSingleScaledImage(
        UploadedFile $file,
        string $directory,
        int $maxWidth,
        int $quality,
        string $prefix = ''
    ): string {
        $category = $this->validateImage($file);

        $uuid = Str::uuid()->toString();
        $relativePath = "{$directory}/{$prefix}{$uuid}.webp";
        $encoder = new WebpEncoder(quality: $quality, strip: true);
        $sourcePath = $file->getPathname();

        $image = null;
        $encoded = null;

        try {
            $image = $this->decodeSingleImage($sourcePath, $category);

            if (($image->width() * $image->height()) > self::MAX_PIXELS) {
                throw ValidationException::withMessages([
                    'image' => "Les dimensions de l'image sont trop élevées (maximum 60 millions de pixels).",
                ]);
            }

            $image->scaleDown(width: $maxWidth);
            $encoded = (string) $image->encode($encoder);
        } catch (ValidationException $e) {
            throw $e;
        } catch (Throwable) {
            throw ValidationException::withMessages([
                'image' => $this->unsupportedDecodeMessage($category),
            ]);
        } finally {
            $this->releaseImageResources($image);
            unset($image);
        }

        try {
            Storage::disk('public')->put($relativePath, $encoded);
        } catch (Throwable $e) {
            $this->deleteFile($relativePath);
            throw $e;
        } finally {
            unset($encoded);
        }

        return $relativePath;
    }

    /**
     * Determine format category strictly from real file content (finfo MIME + magic bytes).
     *
     * @return 'gd'|'heif'|'dng'|null
     */
    protected function resolveFormatCategory(string $path, string $realMime, string $clientExt): ?string
    {
        if (in_array($realMime, self::GD_MIME_TYPES, true)) {
            return 'gd';
        }

        if (in_array($realMime, self::HEIF_MIME_TYPES, true)) {
            return 'heif';
        }

        if (in_array($realMime, self::DNG_MIME_TYPES, true)) {
            return 'dng';
        }

        // Apple ProRAW (.dng) est basé sur le conteneur TIFF : finfo renvoie souvent image/tiff
        if ($realMime === 'image/tiff' && $this->hasTiffMagicHeader($path)) {
            if ($clientExt === 'dng' || $this->imagickIdentifiesAsDng($path)) {
                return 'dng';
            }
        }

        // Certaines versions de libmagic renvoient application/octet-stream pour les conteneurs ISO-BMFF HEIC/HEIF
        if ($realMime === 'application/octet-stream' && $this->hasHeifMagicHeader($path)) {
            return 'heif';
        }

        return null;
    }

    /**
     * Validate GD-supported image headers (JPEG, PNG, WebP), real type, dimensions, and memory safety.
     *
     * @throws ValidationException
     */
    protected function validateGdImageHeaders(string $path): void
    {
        $imageInfo = @getimagesize($path);
        if ($imageInfo === false) {
            throw ValidationException::withMessages([
                'image' => "Le fichier n'est pas une image valide ou est corrompu.",
            ]);
        }

        $width = (int) ($imageInfo[0] ?? 0);
        $height = (int) ($imageInfo[1] ?? 0);
        $imageType = (int) ($imageInfo[2] ?? 0);

        if (!in_array($imageType, [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) {
            throw ValidationException::withMessages([
                'image' => "Format d'image non supporté. Formats acceptés : JPEG, PNG, WebP, HEIC, HEIF, DNG.",
            ]);
        }

        $this->assertSafeDimensionsAndMemory($width, $height, 5);
    }

    /**
     * Validate HEIC/HEIF/DNG headers via Imagick::pingImage() without loading pixels into RAM.
     *
     * @param  'heif'|'dng'  $category
     *
     * @throws ValidationException
     */
    protected function validateImagickHeaders(string $path, string $category): void
    {
        if (!extension_loaded('imagick') || !class_exists(\Imagick::class)) {
            throw ValidationException::withMessages([
                'image' => $this->unsupportedDecodeMessage($category),
            ]);
        }

        $imagick = null;
        try {
            $imagick = new \Imagick();
            if (!$imagick->pingImage($path)) {
                throw ValidationException::withMessages([
                    'image' => $this->unsupportedDecodeMessage($category),
                ]);
            }

            $format = strtoupper((string) $imagick->getImageFormat());
            $allowedFormats = $category === 'heif' ? ['HEIC', 'HEIF'] : ['DNG', 'TIFF', 'TIF'];

            if (!in_array($format, $allowedFormats, true)) {
                throw ValidationException::withMessages([
                    'image' => $this->unsupportedDecodeMessage($category),
                ]);
            }

            $width = (int) $imagick->getImageWidth();
            $height = (int) $imagick->getImageHeight();
        } catch (ValidationException $e) {
            throw $e;
        } catch (Throwable) {
            throw ValidationException::withMessages([
                'image' => $this->unsupportedDecodeMessage($category),
            ]);
        } finally {
            if ($imagick instanceof \Imagick) {
                $imagick->clear();
                $imagick->destroy();
            }
            unset($imagick);
        }

        // DNG 16-bit peut nécessiter ~8 octets/pixel lors du décodage
        $bytesPerPixel = $category === 'dng' ? 8 : 5;
        $this->assertSafeDimensionsAndMemory($width, $height, $bytesPerPixel);
    }

    /**
     * Verify dimensions against MAX_PIXELS and guard against OOM crashes against PHP memory_limit.
     *
     * @throws ValidationException
     */
    protected function assertSafeDimensionsAndMemory(int $width, int $height, int $bytesPerPixel): void
    {
        if ($width <= 0 || $height <= 0) {
            throw ValidationException::withMessages([
                'image' => "Le fichier n'est pas une image valide ou est corrompu.",
            ]);
        }

        $pixels = $width * $height;
        if ($pixels > self::MAX_PIXELS) {
            throw ValidationException::withMessages([
                'image' => "Les dimensions de l'image sont trop élevées (maximum 60 millions de pixels).",
            ]);
        }

        $limitBytes = $this->parseMemoryBytes((string) ini_get('memory_limit'));
        if ($limitBytes > 0) {
            $estimatedNeeded = ($pixels * $bytesPerPixel) + 16777216; // +16 Mo marge runtime
            $available = $limitBytes - memory_get_usage(true);
            if ($estimatedNeeded > $available) {
                throw ValidationException::withMessages([
                    'image' => "La résolution de cette image dépasse la mémoire disponible sur le serveur.",
                ]);
            }
        }
    }

    /**
     * Decode the image once using the appropriate driver (GD for JPEG/PNG/WebP, Imagick for HEIC/HEIF/DNG).
     *
     * @param  'gd'|'heif'|'dng'  $category
     */
    protected function decodeSingleImage(string $path, string $category): ImageInterface
    {
        if ($category === 'gd') {
            return Image::decode($path);
        }

        return ImageManager::usingDriver(ImagickDriver::class)->decodePath($path);
    }

    /**
     * Explicitly release native GD or Imagick resources from memory.
     */
    protected function releaseImageResources(?ImageInterface $image): void
    {
        if ($image === null) {
            return;
        }

        try {
            $native = $image->core()->native();
            if (class_exists(\Imagick::class) && $native instanceof \Imagick) {
                $native->clear();
                $native->destroy();
            }
        } catch (Throwable) {
            // Ignorer les erreurs lors du nettoyage mémoire
        }
    }

    /**
     * Check ISO-BMFF ftyp box magic bytes for HEIC/HEIF containers.
     */
    protected function hasHeifMagicHeader(string $path): bool
    {
        $fh = @fopen($path, 'rb');
        if (!$fh) {
            return false;
        }
        $header = @fread($fh, 16);
        @fclose($fh);

        if (!is_string($header) || strlen($header) < 12) {
            return false;
        }

        if (substr($header, 4, 4) !== 'ftyp') {
            return false;
        }

        $brand = substr($header, 8, 4);

        return in_array($brand, ['heic', 'heix', 'hevc', 'hevx', 'mif1', 'msf1'], true);
    }

    /**
     * Check TIFF magic bytes (II*\0 or MM\0*) used by DNG/Apple ProRAW containers.
     */
    protected function hasTiffMagicHeader(string $path): bool
    {
        $fh = @fopen($path, 'rb');
        if (!$fh) {
            return false;
        }
        $header = @fread($fh, 4);
        @fclose($fh);

        return $header === "\x49\x49\x2A\x00" || $header === "\x4D\x4D\x00\x2A";
    }

    /**
     * Check via Imagick::pingImage() whether a TIFF-based file is explicitly identified as DNG.
     */
    protected function imagickIdentifiesAsDng(string $path): bool
    {
        if (!extension_loaded('imagick') || !class_exists(\Imagick::class)) {
            return false;
        }

        $imagick = null;
        try {
            $imagick = new \Imagick();
            if (!$imagick->pingImage($path)) {
                return false;
            }

            return strtoupper((string) $imagick->getImageFormat()) === 'DNG';
        } catch (Throwable) {
            return false;
        } finally {
            if ($imagick instanceof \Imagick) {
                $imagick->clear();
                $imagick->destroy();
            }
        }
    }

    /**
     * Clear, user-friendly French error message when a format cannot be decoded.
     *
     * @param  'gd'|'heif'|'dng'  $category
     */
    protected function unsupportedDecodeMessage(string $category): string
    {
        return match ($category) {
            'dng' => "Ce fichier RAW/DNG n'est pas pris en charge par le décodeur disponible sur le serveur. Veuillez enregistrer ou exporter la photo au format JPEG.",
            'heif' => "Ce fichier HEIC/HEIF n'est pas pris en charge par le décodeur disponible sur le serveur. Veuillez enregistrer la photo au format JPEG.",
            default => "Le fichier image est invalide ou corrompu.",
        };
    }

    /**
     * Parse PHP memory_limit INI string into bytes (-1 returns -1 for unlimited).
     */
    protected function parseMemoryBytes(string $val): int
    {
        $val = trim($val);
        if ($val === '' || $val === '-1') {
            return -1;
        }

        $last = strtolower($val[strlen($val) - 1]);
        $valInt = (int) $val;

        return match ($last) {
            'g' => $valInt * 1024 * 1024 * 1024,
            'm' => $valInt * 1024 * 1024,
            'k' => $valInt * 1024,
            default => $valInt,
        };
    }
}

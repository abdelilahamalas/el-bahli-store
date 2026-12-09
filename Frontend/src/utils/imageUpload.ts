export const MAX_IMAGE_SIZE = 50 * 1024 * 1024 // 50 Mo (sélection utilisateur)
export const MAX_UPLOAD_BYTES = 3 * 1024 * 1024 // 3 Mo (plafond cible par requête vers le CDN Hostinger)

const INITIAL_MAX_DIMENSION = 2000
const INITIAL_QUALITY = 0.85
const QUALITY_STEPS = [0.8, 0.75, 0.7, 0.65]
const DIMENSION_STEPS = [1800, 1600]

export const UNCOMPRESSIBLE_FORMAT_MESSAGE =
  "Ce format ne peut pas être réduit dans ce navigateur. Exportez la photo en JPEG et réessayez."

export const UPLOAD_NETWORK_ERROR_MESSAGE =
  "Envoi interrompu. Réessayez (photo trop lourde ou connexion instable)."

export const IMAGE_ACCEPT_ATTR =
  "image/jpeg,image/jpg,image/png,image/webp,image/heic,image/heif,image/x-adobe-dng,image/dng,.jpg,.jpeg,.png,.webp,.heic,.heif,.dng"

const NON_IMAGE_MIME_PREFIXES = ["text/", "video/", "audio/"]
const EXPLICIT_REJECTED_MIMES = new Set([
  "application/pdf",
  "application/x-php",
  "application/javascript",
  "text/javascript",
  "application/x-sh",
  "application/x-msdownload",
  "image/svg+xml",
])

const NON_BROWSER_PREVIEW_EXTENSIONS = new Set(["dng", "raw", "cr2", "nef", "arw", "tiff", "tif"])

interface DecodedImageSource {
  width: number
  height: number
  draw: (ctx: CanvasRenderingContext2D, targetWidth: number, targetHeight: number) => void
  release: () => void
}

/**
 * Valide un fichier image côté client avant envoi.
 * Remarque Safari iOS : ne rejette pas un fichier si file.type est vide ou générique,
 * car la validation réelle binaire s'effectue côté serveur.
 */
export function validateClientImageFile(
  file: File
): { valid: true } | { valid: false; message: string } {
  if (file.size <= 0) {
    return {
      valid: false,
      message: "Le fichier sélectionné est vide ou invalide.",
    }
  }

  if (file.size > MAX_IMAGE_SIZE) {
    return {
      valid: false,
      message: "L’image ne doit pas dépasser 50 Mo.",
    }
  }

  const mime = (file.type || "").toLowerCase().trim()
  if (mime !== "" && mime !== "application/octet-stream") {
    const isRejectedPrefix = NON_IMAGE_MIME_PREFIXES.some((prefix) => mime.startsWith(prefix))
    if (isRejectedPrefix || EXPLICIT_REJECTED_MIMES.has(mime)) {
      return {
        valid: false,
        message: "Format de fichier non pris en charge. Formats acceptés : JPG, PNG, WebP, HEIC, HEIF, DNG.",
      }
    }
  }

  return { valid: true }
}

/**
 * Décode une image côté navigateur avec respect d'orientation EXIF si disponible.
 */
async function decodeImageForCanvas(file: File): Promise<DecodedImageSource> {
  if (typeof createImageBitmap === "function") {
    try {
      const bitmap = await createImageBitmap(file, { imageOrientation: "from-image" })
      if (bitmap.width > 0 && bitmap.height > 0) {
        return {
          width: bitmap.width,
          height: bitmap.height,
          draw: (ctx, w, h) => ctx.drawImage(bitmap, 0, 0, w, h),
          release: () => {
            bitmap.close()
          },
        }
      }
      bitmap.close()
    } catch {
      // Fallback vers <img> + canvas ci-dessous (ex. navigateur sans support d'option imageOrientation ou format)
    }
  }

  const objectUrl = URL.createObjectURL(file)
  try {
    const img = await new Promise<HTMLImageElement>((resolve, reject) => {
      const element = new Image()
      element.onload = () => resolve(element)
      element.onerror = () => reject(new Error("Impossible de décoder l'image."))
      element.src = objectUrl
    })

    const width = img.naturalWidth || img.width
    const height = img.naturalHeight || img.height
    if (width <= 0 || height <= 0) {
      throw new Error("Dimensions d'image invalides.")
    }

    return {
      width,
      height,
      draw: (ctx, w, h) => ctx.drawImage(img, 0, 0, w, h),
      release: () => {
        URL.revokeObjectURL(objectUrl)
      },
    }
  } catch (err) {
    URL.revokeObjectURL(objectUrl)
    throw err
  }
}

/**
 * Encode un canvas vers un Blob au format demandé.
 */
function encodeCanvasToBlob(
  canvas: HTMLCanvasElement,
  mimeType: string,
  quality: number
): Promise<Blob> {
  return new Promise((resolve, reject) => {
    canvas.toBlob(
      (blob) => {
        if (!blob) {
          reject(new Error("Échec de l'encodage de l'image."))
          return
        }
        resolve(blob)
      },
      mimeType,
      quality
    )
  })
}

/**
 * Remplace l'extension du nom de fichier pour correspondre au format encodé.
 */
function buildRenamedFile(originalFile: File, blob: Blob): File {
  const ext = blob.type === "image/webp" ? "webp" : "jpg"
  const baseName = originalFile.name.replace(/\.[^/.]+$/, "").trim() || "photo"
  return new File([blob], `${baseName}.${ext}`, {
    type: blob.type || "image/jpeg",
    lastModified: originalFile.lastModified || Date.now(),
  })
}

/**
 * Compresse une image côté navigateur avant l'envoi afin de rester sous MAX_UPLOAD_BYTES (3 Mo).
 * - Si le fichier d'origine fait déjà <= 3 Mo, il est renvoyé tel quel sans recompression.
 * - Si le fichier > 3 Mo ne peut pas être décodé dans le navigateur (ex. DNG, ou HEIC hors Safari),
 *   lève une erreur explicite en français.
 */
export async function compressImageForUpload(file: File): Promise<File> {
  if (file.size <= MAX_UPLOAD_BYTES) {
    return file
  }

  let decoded: DecodedImageSource
  try {
    decoded = await decodeImageForCanvas(file)
  } catch {
    throw new Error(UNCOMPRESSIBLE_FORMAT_MESSAGE)
  }

  const canvas = document.createElement("canvas")
  try {
    const ctx = canvas.getContext("2d")
    if (!ctx) {
      throw new Error(UNCOMPRESSIBLE_FORMAT_MESSAGE)
    }

    // Déterminer le format de sortie (JPEG par défaut ; WebP possible pour PNG si réellement supporté)
    const isPng =
      (file.type || "").toLowerCase() === "image/png" ||
      file.name.toLowerCase().endsWith(".png")

    const renderAndEncode = async (maxDim: number, mimeType: string, quality: number): Promise<Blob> => {
      const maxSide = Math.max(decoded.width, decoded.height)
      const scale = Math.min(1, maxDim / maxSide)
      const targetWidth = Math.max(1, Math.round(decoded.width * scale))
      const targetHeight = Math.max(1, Math.round(decoded.height * scale))

      if (canvas.width !== targetWidth || canvas.height !== targetHeight) {
        canvas.width = targetWidth
        canvas.height = targetHeight
        ctx.imageSmoothingEnabled = true
        ctx.imageSmoothingQuality = "high"
        if (mimeType === "image/jpeg") {
          ctx.fillStyle = "#ffffff"
          ctx.fillRect(0, 0, targetWidth, targetHeight)
        } else {
          ctx.clearRect(0, 0, targetWidth, targetHeight)
        }
        decoded.draw(ctx, targetWidth, targetHeight)
      }

      const blob = await encodeCanvasToBlob(canvas, mimeType, quality)
      // Si WebP n'est pas supporté en encodage, certains navigateurs retombent sur image/png : repasser en JPEG
      if (mimeType === "image/webp" && blob.type !== "image/webp") {
        canvas.width = 0
        return renderAndEncode(maxDim, "image/jpeg", quality)
      }
      return blob
    }

    const preferredMime = isPng ? "image/webp" : "image/jpeg"

    // 1. Premier essai : <= 2000 px, qualité 0.85
    let bestBlob = await renderAndEncode(INITIAL_MAX_DIMENSION, preferredMime, INITIAL_QUALITY)
    if (bestBlob.size <= MAX_UPLOAD_BYTES) {
      return buildRenamedFile(file, bestBlob)
    }

    const activeMime = bestBlob.type === "image/webp" ? "image/webp" : "image/jpeg"

    // 2. Réduction progressive de la qualité à 2000 px (0.8 -> 0.75 -> 0.7 -> 0.65)
    for (const q of QUALITY_STEPS) {
      const candidate = await renderAndEncode(INITIAL_MAX_DIMENSION, activeMime, q)
      if (candidate.size < bestBlob.size) {
        bestBlob = candidate
      }
      if (candidate.size <= MAX_UPLOAD_BYTES) {
        return buildRenamedFile(file, candidate)
      }
    }

    // 3. Réduction progressive de la dimension (1800 px, puis 1600 px) avec paliers de qualité
    const qualitiesForReducedDim = [INITIAL_QUALITY, ...QUALITY_STEPS]
    for (const dim of DIMENSION_STEPS) {
      for (const q of qualitiesForReducedDim) {
        const candidate = await renderAndEncode(dim, activeMime, q)
        if (candidate.size < bestBlob.size) {
          bestBlob = candidate
        }
        if (candidate.size <= MAX_UPLOAD_BYTES) {
          return buildRenamedFile(file, candidate)
        }
      }
    }

    // Si malgré tout le PNG WebP dépassait encore 3 Mo, basculer en JPEG à 1600 px
    if (activeMime === "image/webp") {
      canvas.width = 0
      for (const q of [0.8, 0.7, 0.65]) {
        const jpegCandidate = await renderAndEncode(1600, "image/jpeg", q)
        if (jpegCandidate.size <= MAX_UPLOAD_BYTES) {
          return buildRenamedFile(file, jpegCandidate)
        }
        if (jpegCandidate.size < bestBlob.size) {
          bestBlob = jpegCandidate
        }
      }
    }

    if (bestBlob.size <= MAX_UPLOAD_BYTES) {
      return buildRenamedFile(file, bestBlob)
    }

    throw new Error(UNCOMPRESSIBLE_FORMAT_MESSAGE)
  } finally {
    canvas.width = 0
    canvas.height = 0
    decoded.release()
  }
}

/**
 * Compresse les fichiers images (> 3 Mo) présents dans un FormData avant envoi.
 */
export async function compressFormDataImages(formData: FormData): Promise<FormData> {
  const entries = Array.from(formData.entries())
  const needsCompression = entries.some(
    ([, val]) => val instanceof File && val.size > MAX_UPLOAD_BYTES
  )
  if (!needsCompression) {
    return formData
  }

  const nextFormData = new FormData()
  for (const [key, value] of entries) {
    if (value instanceof File && value.size > MAX_UPLOAD_BYTES) {
      const compressed = await compressImageForUpload(value)
      nextFormData.append(key, compressed, compressed.name)
    } else {
      nextFormData.append(key, value)
    }
  }
  return nextFormData
}

/**
 * Indique si le navigateur a une chance de prévisualiser le fichier via <img>.
 * Les fichiers RAW/DNG ne sont jamais directement affichables dans <img> sur la majorité des navigateurs.
 */
export function shouldAttemptNativePreview(file: File): boolean {
  const mime = (file.type || "").toLowerCase()
  if (mime.includes("dng") || mime.includes("tiff")) {
    return false
  }
  const ext = file.name.split(".").pop()?.toLowerCase() || ""
  if (NON_BROWSER_PREVIEW_EXTENSIONS.has(ext)) {
    return false
  }
  return true
}

/**
 * Retourne un badge court lisible pour la vignette de remplacement (ex: DNG, HEIC).
 */
export function getImageFormatLabel(file: File): string {
  const ext = file.name.split(".").pop()?.trim().toUpperCase()
  if (ext && ext.length <= 5) {
    return ext
  }
  const mime = (file.type || "").toLowerCase()
  if (mime.includes("heic")) return "HEIC"
  if (mime.includes("heif")) return "HEIF"
  if (mime.includes("dng")) return "DNG"
  return "IMAGE"
}

/**
 * Formate la taille d'un fichier en Ko ou Mo.
 */
export function formatFileSize(bytes: number): string {
  if (bytes >= 1024 * 1024) {
    return `${(bytes / (1024 * 1024)).toFixed(1)} Mo`
  }
  return `${Math.max(1, Math.round(bytes / 1024))} Ko`
}

/**
 * Extrait le message d'erreur français le plus précis d'une réponse Axios / Laravel 422
 * ou d'un échec d'upload réseau (ex. coupure hcdn / connexion instable).
 */
export function extractAxiosErrorMessage(
  err: unknown,
  fallback: string,
  isUploadRequest = false
): string {
  if (err && typeof err === "object" && "response" in err) {
    const axErr = err as {
      isAxiosError?: boolean
      response?: {
        data?: {
          message?: string
          errors?: Record<string, string[]>
        }
      }
    }

    if (!axErr.response && isUploadRequest) {
      return UPLOAD_NETWORK_ERROR_MESSAGE
    }

    const errors = axErr.response?.data?.errors
    if (errors && typeof errors === "object") {
      const firstKey = Object.keys(errors)[0]
      if (firstKey && Array.isArray(errors[firstKey]) && errors[firstKey][0]) {
        return errors[firstKey][0]
      }
    }
    if (axErr.response?.data?.message) {
      return axErr.response.data.message
    }
  } else if (
    isUploadRequest &&
    err &&
    typeof err === "object" &&
    "isAxiosError" in err &&
    (err as { isAxiosError?: boolean }).isAxiosError
  ) {
    return UPLOAD_NETWORK_ERROR_MESSAGE
  }

  if (err instanceof Error && err.message) {
    return err.message
  }

  return fallback
}

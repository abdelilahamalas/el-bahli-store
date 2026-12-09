export const MAX_IMAGE_SIZE = 50 * 1024 * 1024 // 50 Mo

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
 * Extrait le message d'erreur français le plus précis d'une réponse Axios / Laravel 422.
 */
export function extractAxiosErrorMessage(err: unknown, fallback: string): string {
  if (err && typeof err === "object" && "response" in err) {
    const axErr = err as {
      response?: {
        data?: {
          message?: string
          errors?: Record<string, string[]>
        }
      }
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
  }

  if (err instanceof Error && err.message) {
    return err.message
  }

  return fallback
}

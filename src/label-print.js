// Gemeinsame Etikettenformate und QR-Erstellung (#164). Die
// Formate sind bewusst gängige A4-/Etikettenbogen-Größen; ein
// Drucker wird weder erkannt noch als Status behauptet.
export const LABEL_SIZES = [
  { key: 'gross', label: 'Groß (94 × 62 mm)' },
  { key: 'kompakt', label: 'Kompakt (62 × 42 mm)' },
];

export function isLabelSize(value) {
  return LABEL_SIZES.some(size => size.key === value);
}

// QR-Erstellung darf nie endlos im Ladezustand bleiben: Nach dem
// Zeitlimit meldet die UI einen deutschen Fehler mit Retry. Der
// Generator ist injizierbar, damit Fehler/Timeout testbar sind.
export async function createLabelQr(generate, timeoutMs = 5000) {
  let timer;
  try {
    return await Promise.race([
      Promise.resolve().then(generate),
      new Promise((_, reject) => {
        timer = setTimeout(() => reject(new Error('QR-Zeitlimit')), timeoutMs);
      }),
    ]);
  } finally {
    clearTimeout(timer);
  }
}

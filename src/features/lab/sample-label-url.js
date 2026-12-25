export function buildSampleQrUrl(sampleId, tenantId, baseUrl) {
  if (!Number.isSafeInteger(sampleId) || sampleId < 1
    || !Number.isSafeInteger(tenantId) || tenantId < 1) {
    throw new TypeError('Ungültige Probenreferenz.');
  }
  const url = new URL(baseUrl);
  if (!['http:', 'https:'].includes(url.protocol)) {
    throw new TypeError('Ungültige Zieladresse.');
  }
  url.username = '';
  url.password = '';
  url.search = '';
  url.hash = new URLSearchParams({
    sample: String(sampleId),
    tenant: String(tenantId),
  }).toString();
  return url.toString();
}

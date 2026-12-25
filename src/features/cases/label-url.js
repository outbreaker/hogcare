export function buildCaseQrUrl(caseId, tenantId, baseUrl) {
  if (!Number.isSafeInteger(caseId) || caseId < 1
    || !Number.isSafeInteger(tenantId) || tenantId < 1) {
    throw new TypeError('Ungültige Fallreferenz.');
  }
  const url = new URL(baseUrl);
  if (!['http:', 'https:'].includes(url.protocol)) {
    throw new TypeError('Ungültige Zieladresse.');
  }
  url.username = '';
  url.password = '';
  url.search = '';
  url.hash = new URLSearchParams({
    case: String(caseId),
    tenant: String(tenantId),
  }).toString();
  return url.toString();
}

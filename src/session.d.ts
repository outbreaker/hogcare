export const SESSION_EXPIRED_EVENT: string;
export function isSessionExpiredResponse(
  url: string, status: number, code: string | null | undefined, base: string): boolean;
export function installSessionExpiryFetch(win: Window): boolean;

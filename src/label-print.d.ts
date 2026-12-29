export type LabelSize = 'gross' | 'kompakt';
export const LABEL_SIZES: readonly { key: LabelSize; label: string }[];
export function isLabelSize(value: string): value is LabelSize;
export function createLabelQr(generate: () => Promise<string>, timeoutMs?: number): Promise<string>;

export type MainView = 'uebersicht' | 'tagesliste' | 'faelle' | 'labor'
  | 'plaetze' | 'teams-organisation' | 'schichten' | 'statistik'
  | 'verwaltung' | 'einstellungen';
export const MAIN_VIEWS: MainView[];
export const DEFAULT_MAIN_VIEW: MainView;
export function isMainView(view: string): view is MainView;
export function parseMainView(hash: string | null | undefined): MainView | null;
export function mainViewHash(hash: string | null | undefined, view: string): string;
export type AdminTab = 'mitglieder' | 'einladungen' | 'rechte'
  | 'stationen' | 'listen' | 'branding' | 'audit' | 'export'
  | 'aufbewahrung';
export const ADMIN_TABS: AdminTab[];
export function parseAdminTab(hash: string | null | undefined): AdminTab | null;
export function adminTabHash(hash: string | null | undefined, tab: string): string;

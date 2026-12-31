export type MainView = 'uebersicht' | 'tagesliste' | 'faelle' | 'labor'
  | 'plaetze' | 'teams' | 'organisation' | 'schichten' | 'statistik'
  | 'verwaltung' | 'einstellungen';
export const MAIN_VIEWS: MainView[];
export const DEFAULT_MAIN_VIEW: MainView;
export function isMainView(view: string): view is MainView;
export function parseMainView(hash: string | null | undefined): MainView | null;
export function mainViewHash(hash: string | null | undefined, view: string): string;

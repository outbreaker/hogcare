import React from 'react';
import { createRoot } from 'react-dom/client';
import App from './App';
import { installSessionExpiryFetch } from './session.js';
import './styles.css';
// Vor dem ersten Render installieren, damit auch der initiale
// Sitzungs-Check und alle Komponenten-Fetches zentral beobachtet werden.
installSessionExpiryFetch(window);
createRoot(document.getElementById('root')!).render(<React.StrictMode><App/></React.StrictMode>);

import { useEffect } from 'react';
import { listenForWalks } from '../apps/liveWalk';
import { listenForAppointments } from '../apps/liveAppointments';
import { Routes, Route, Navigate, useParams } from 'react-router-dom';
import { useAppRuntimeStore } from '../../stores/appRuntimeStore';
import { startFlowDispatcher } from '../../client-runtime/flows/flowDispatcher';
import { AppRuntimeThemeProvider } from './AppRuntimeThemeProvider';
import { AppRuntimeAuthGuard } from './AppRuntimeAuthGuard';
import { AppRuntimeShell } from './AppRuntimeShell';
import { DemoDataTag } from './DemoDataTag';
import { AokieWorkspace } from './AokieWorkspace';
import { AppHomeScreen } from './AppHomeScreen';
import { AppFormView } from './AppFormView';
import { AppDataTable } from './AppDataTable';
import { AppRecordsBrowser } from './AppRecordsBrowser';
import { AppReports } from './AppReports';
import { AppResponseDetail } from './AppResponseDetail';
import { AppAnalytics } from './AppAnalytics';
import { AppUserProfile } from './AppUserProfile';

/**
 * Blocks direct navigation into a data-only (`hidden`) form: no fill view,
 * records grid, record detail or analytics — the form's data exists purely for
 * other screens' SDK reads/writes. Single choke point for all /form/:formId
 * routes; the menu never renders an entry for these either.
 */
function HiddenFormGuard({ children }: { children: React.ReactNode }) {
  const { formId } = useParams();
  const config = useAppRuntimeStore((s) => s.config);
  const hidden = config?.forms.find((f) => f.formId === formId)?.hidden === true;
  if (hidden) return <Navigate to="." replace />;
  return <>{children}</>;
}

export function AppRuntimeRoot() {
  const { appSlug } = useParams();
  const { initialize, config, reset } = useAppRuntimeStore();
  const canRunFlows = useAppRuntimeStore(state => state.canRunFlows());

  useEffect(() => {
    if (appSlug) {
      initialize(appSlug);
    }
    return () => {
      reset();
    };
  }, [appSlug, initialize, reset]);

  // FormLogic Flows (docs/FORMLOGIC_FLOWS.md §5): start the event dispatcher once the
  // runtime config is loaded (member session established). Inert for apps without flows;
  // stops on unload / app switch. Keyed on the app id so config saves don't restart it.
  // Only for a viewer who may run flows: the server refuses the runtime flow surface to any
  // other member (403), so starting it for them only logged that refusal on every visit.
  const appId = config?.app?.id;
  useEffect(() => {
    if (!appSlug || !appId || !canRunFlows) return;
    return startFlowDispatcher(appSlug, { id: appId });
  }, [appSlug, appId, canRunFlows]);

  const ownerDesk = config?.app.canManage === true && config.app.settings?.aokieWorkspace === true &&
    config.app.slug === appSlug;
  useEffect(() => {
    if (!ownerDesk || !appId || !appSlug || !canRunFlows) return;
    const desk = { id: appId, slug: appSlug };
    const stopWalks = listenForWalks(desk);
    const stopAppointments = listenForAppointments(desk);
    return () => { stopWalks(); stopAppointments(); };
  }, [appSlug, appId, canRunFlows, ownerDesk]);

  // Point the browser at THIS app's dynamic manifest + theme-color so an
  // installed PWA uses the owner-configured install name/theme instead of the
  // generic platform identity. Same-origin '/api' keeps start_url/scope valid.
  // Restores the platform manifest/theme-color when leaving the runtime.
  useEffect(() => {
    if (!appSlug) return;
    const apiBase = import.meta.env.VITE_API_URL || '/api';
    const manifestHref = `${apiBase}/app/${appSlug}/manifest.json`;

    const link = document.querySelector<HTMLLinkElement>('link[rel="manifest"]');
    const prevManifest = link?.getAttribute('href') ?? null;
    const prevCross = link?.getAttribute('crossorigin') ?? null;
    if (link) {
      link.setAttribute('href', manifestHref);
      // The per-app manifest is cross-origin (API host) and the endpoint returns
      // ACAO + Allow-Credentials, so fetch it credentialed — otherwise the browser
      // can't read the cross-origin manifest and won't offer install.
      link.setAttribute('crossorigin', 'use-credentials');
    }

    // White-label the iOS home-screen icon (iOS uses apple-touch-icon over the
    // manifest icons), so an installed deployed app shows the app's own logo.
    const touch = document.querySelector<HTMLLinkElement>('link[rel="apple-touch-icon"]');
    const prevTouch = touch?.getAttribute('href') ?? null;
    if (touch && config?.app?.logoUrl) touch.setAttribute('href', config.app.logoUrl);

    const themeColor = config?.app?.settings?.pwaThemeColor || config?.app?.theme?.primaryColor;
    let meta = document.querySelector<HTMLMetaElement>('meta[name="theme-color"]');
    const prevTheme = meta?.getAttribute('content') ?? null;
    if (themeColor) {
      if (!meta) {
        meta = document.createElement('meta');
        meta.setAttribute('name', 'theme-color');
        document.head.appendChild(meta);
      }
      meta.setAttribute('content', themeColor);
    }

    return () => {
      if (link && prevManifest) {
        link.setAttribute('href', prevManifest);
        if (prevCross === null) link.removeAttribute('crossorigin');
        else link.setAttribute('crossorigin', prevCross);
      }
      if (touch && prevTouch) touch.setAttribute('href', prevTouch);
      if (meta && prevTheme !== null) meta.setAttribute('content', prevTheme);
    };
  }, [appSlug, config]);

  // Set the tab title to the app's own name (no "· FormLogic" suffix — these
  // runtimes are white-labeled), restoring the platform title on the way out.
  useEffect(() => {
    const name = config?.app?.name;
    if (!name) return;
    const prev = document.title;
    document.title = name;
    return () => { document.title = prev; };
  }, [config?.app?.name]);

  return (
    <AppRuntimeThemeProvider theme={config?.app?.theme}>
      <AppRuntimeAuthGuard>
        <AppRuntimeShell>
          <Routes>
            <Route path="/" element={<AppHomeScreen />} />
            <Route path="/aokie" element={<AokieWorkspace />} />
            <Route path="/records" element={<AppRecordsBrowser />} />
            <Route path="/reports" element={<AppReports />} />
            <Route path="/form/:formId" element={<HiddenFormGuard><AppFormView /></HiddenFormGuard>} />
            <Route path="/form/:formId/responses" element={<HiddenFormGuard><AppDataTable /></HiddenFormGuard>} />
            <Route path="/form/:formId/responses/:responseId" element={<HiddenFormGuard><AppResponseDetail /></HiddenFormGuard>} />
            <Route path="/form/:formId/analytics" element={<HiddenFormGuard><AppAnalytics /></HiddenFormGuard>} />
            <Route path="/profile" element={<AppUserProfile />} />
            <Route path="*" element={<Navigate to="." replace />} />
          </Routes>
        </AppRuntimeShell>
        {/* Demo-account sessions get a persistent corner tag + fictional-data
            disclaimer on every app screen (renders nothing for real accounts). */}
        <DemoDataTag />
      </AppRuntimeAuthGuard>
    </AppRuntimeThemeProvider>
  );
}

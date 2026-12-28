import React, { useEffect, useRef, useState } from 'react';
import { BrowserRouter, Outlet, Routes, Route, Navigate, useLocation, useNavigate } from 'react-router-dom';
import { isFormLogicMainHost } from './client-runtime/detectEnvironment';
import { isPublicPath } from './lib/publicPaths';
import { pagePlace } from './lib/pagePlace';
import { NotFound } from './pages/NotFound';
import { SignedInRedirect } from './components/auth/SignedInRedirect';
import { useAuthStore } from './stores/authStore';
import { useFormStore } from './stores/formStore';
import { useUIStore } from './stores/uiStore';
import { useAppStore } from './stores/appStore';
import { ToastContainer } from './components/ui/Toast';
import { AppLocalAccessPrompt } from './components/desktop/AppLocalAccessPrompt';
import { BotGuideGate } from './components/guide/BotGuideGate';
import { ErrorBoundary } from './components/ErrorBoundary';
import { ThemeManager } from './components/ui/ThemeManager';
import { lazyWithRetry } from './lib/lazyWithRetry';
import { readCsrfToken } from './lib/csrf';
import { restorePlatformHead } from './lib/domainHead';

// The landing page and Home are each other's dead weight, so neither is in the first download:
// startFirstPage() asks for the one this visit opens on as the app starts.
const loadLanding = () => import('./pages/Landing');
const loadAppShell = () => import('./components/layout/AppShell');
const loadDashboard = () => import('./pages/Dashboard');
const Landing = lazyWithRetry(() => loadLanding().then(m => ({ default: m.Landing })));
const AppShell = lazyWithRetry(() => loadAppShell().then(m => ({ default: m.AppShell })));
const Dashboard = lazyWithRetry(() => loadDashboard().then(m => ({ default: m.Dashboard })));

const HostedAppPage = lazyWithRetry(() => import('./pages/apps/HostedAppPage'));
const NativeAppPage = lazyWithRetry(() => import('./pages/apps/NativeAppPage'));

// Lazy load pages for better performance
const FormsList = lazyWithRetry(() => import('./pages/FormsList').then(m => ({ default: m.FormsList })));
const Settings = lazyWithRetry(() => import('./pages/Settings').then(m => ({ default: m.Settings })));
const OpenInApp = lazyWithRetry(() => import('./pages/OpenInApp').then(m => ({ default: m.OpenInApp })));
const DeviceCheck = lazyWithRetry(() => import('./pages/DeviceCheck').then(m => ({ default: m.DeviceCheck })));
const DownloadPage = lazyWithRetry(() => import('./pages/DownloadPage').then(m => ({ default: m.DownloadPage })));
const LegalPage = lazyWithRetry(() => import('./pages/LegalPage').then(m => ({ default: m.LegalPage })));
const AcceptInvite = lazyWithRetry(() => import('./pages/AcceptInvite').then(m => ({ default: m.AcceptInvite })));
const ForgotPassword = lazyWithRetry(() => import('./pages/ForgotPassword').then(m => ({ default: m.ForgotPassword })));
const ResetPassword = lazyWithRetry(() => import('./pages/ResetPassword').then(m => ({ default: m.ResetPassword })));
const SyncConflictDialog = lazyWithRetry(() => import('./components/sync/SyncConflictDialog').then(m => ({ default: m.SyncConflictDialog })));
const TrashPage = lazyWithRetry(() => import('./pages/TrashPage').then(m => ({ default: m.TrashPage })));
// Platform admin panel — routed pages under /admin/* (AdminLayout guards non-admins)
const AdminLayout = lazyWithRetry(() => import('./pages/admin/AdminLayout').then(m => ({ default: m.AdminLayout })));
const AdminOverview = lazyWithRetry(() => import('./pages/admin/AdminOverview').then(m => ({ default: m.AdminOverview })));
const AdminUsers = lazyWithRetry(() => import('./pages/admin/AdminUsers').then(m => ({ default: m.AdminUsers })));
const AdminUserDetail = lazyWithRetry(() => import('./pages/admin/AdminUserDetail').then(m => ({ default: m.AdminUserDetail })));
const AdminPlatform = lazyWithRetry(() => import('./pages/admin/AdminPlatform').then(m => ({ default: m.AdminPlatform })));
const AdminUpgrade = lazyWithRetry(() => import('./pages/admin/AdminUpgrade').then(m => ({ default: m.AdminUpgrade })));
const AdminActivity = lazyWithRetry(() => import('./pages/admin/AdminActivity').then(m => ({ default: m.AdminActivity })));
const AdminDoctor = lazyWithRetry(() => import('./pages/admin/AdminDoctor').then(m => ({ default: m.AdminDoctor })));
// Acting mode: the REAL owner UIs (app manager, builder, flows) mounted for another
// user's resources — AdminActingBoundary resolves the owner + rewrites API calls.
const AdminConfirmHost = lazyWithRetry(() => import('./components/admin/AdminConfirmHost').then(m => ({ default: m.AdminConfirmHost })));
const AdminActingBoundary = lazyWithRetry(() => import('./components/admin/AdminActingBoundary').then(m => ({ default: m.AdminActingBoundary })));
const AdminRecordCounts = lazyWithRetry(() => import('./components/admin/AdminRecordCounts').then(m => ({ default: m.AdminRecordCounts })));
const FlowsWorkspace = lazyWithRetry(() => import('./pages/flows/FlowsWorkspace').then(m => ({ default: m.FlowsWorkspace })));
const DiagramsIndex = lazyWithRetry(() => import('./pages/diagrams/DiagramsIndex'));
const DiagramsEntry = lazyWithRetry(() => import('./pages/diagrams/DiagramsEntry'));
const ConnectAiWizard = lazyWithRetry(() => import('./pages/ConnectAiWizard'));
const DiagramPage = lazyWithRetry(() => import('./pages/diagrams/DiagramPage'));
const Billing = lazyWithRetry(() => import('./pages/Billing').then(m => ({ default: m.Billing })));
const FormBuilder = lazyWithRetry(() => import('./pages/FormBuilder'));
const FormPreview = lazyWithRetry(() => import('./pages/FormPreview'));
const FormAnalytics = lazyWithRetry(() => import('./pages/FormAnalytics'));
const CustomScreenPlay = lazyWithRetry(() => import('./pages/CustomScreenPlay'));
const CustomScreenStudio = lazyWithRetry(() => import('./pages/CustomScreenStudio'));
const AppHomeStudio = lazyWithRetry(() => import('./pages/AppHomeStudio'));
const DomainLaunchRouter = lazyWithRetry(() => import('./pages/DomainLaunchRouter').then(m => ({ default: m.DomainLaunchRouter })));
const FormResponse = lazyWithRetry(() => import('./pages/FormResponse'));
const FormResponses = lazyWithRetry(() => import('./pages/FormResponses'));
const ResponseWorkspace = lazyWithRetry(() => import('./components/responses/ResponseWorkspace'));
const FormResponseView = lazyWithRetry(() => import('./pages/FormResponseView'));
const Login = lazyWithRetry(() => import('./pages/Login').then(m => ({ default: m.Login })));
const AppDomainSignIn = lazyWithRetry(() => import('./pages/AppDomainSignIn').then(m => ({ default: m.AppDomainSignIn })));
const PluginVerifyPage = lazyWithRetry(() => import('./pages/verify/PluginVerifyPage').then(m => ({ default: m.PluginVerifyPage })));
const SoftnDirectoryApprove = lazyWithRetry(() => import('./pages/SoftnDirectoryApprove').then(m => ({ default: m.SoftnDirectoryApprove })));
const Signup = lazyWithRetry(() => import('./pages/Signup').then(m => ({ default: m.Signup })));

// Lazy load app admin pages
const AppsDashboard = lazyWithRetry(() => import('./pages/apps/AppsDashboard').then(m => ({ default: m.AppsDashboard })));
const AppManagementPages = lazyWithRetry(() => import('./components/layout/AppManagementPages').then(m => ({ default: m.AppManagementPages })));
// The forms editor shares app navigation with the hosted project workspace.
const AppStudio = lazyWithRetry(() => import('./pages/apps/AppStudio').then(m => ({ default: m.AppStudio })));
const AppCreateStart = lazyWithRetry(() => import('./pages/apps/AppCreateStart').then(m => ({ default: m.AppCreateStart })));
const SoftnAppWorkspace = lazyWithRetry(() => import('./pages/apps/SoftnAppWorkspace').then(m => ({ default: m.SoftnAppWorkspace })));
const AppSettingsPage = lazyWithRetry(() => import('./pages/apps/AppSettings').then(m => ({ default: m.AppSettings })));
const AppFormManager = lazyWithRetry(() => import('./pages/apps/AppFormManager').then(m => ({ default: m.AppFormManager })));
const AppUserManager = lazyWithRetry(() => import('./pages/apps/AppUserManager').then(m => ({ default: m.AppUserManager })));
const AppRoleEditor = lazyWithRetry(() => import('./pages/apps/AppRoleEditor').then(m => ({ default: m.AppRoleEditor })));
const AppDeploySettings = lazyWithRetry(() => import('./pages/apps/AppDeploySettings').then(m => ({ default: m.AppDeploySettings })));
const AppRelationsManager = lazyWithRetry(() => import('./pages/apps/AppRelationsManager').then(m => ({ default: m.AppRelationsManager })));
const AppRecords = lazyWithRetry(() => import('./pages/apps/AppRecords').then(m => ({ default: m.AppRecords })));

// Lazy load app runtime
const AppRuntimeRoot = lazyWithRetry(() => import('./components/app-runtime/AppEntryRouter').then(m => ({ default: m.AppEntryRouter })));

// Lazy load pack marketplace pages
const Suites = lazyWithRetry(() => import('./pages/Suites'));
const suiteCatalogue = <>
  <Route path="/suites" element={<Suites />} />
  <Route path="/suites/:slug" element={<Suites />} />
</>;
const IndependentReview = lazyWithRetry(() => import('./pages/apps/IndependentReview'));
const SuiteHandoff = lazyWithRetry(() => import('./pages/apps/SuiteHandoff'));
const suiteWorkspaces = <>
  <Route path="/suite-handoffs/:id" element={<SuiteHandoff />} />
  <Route path="/apps/:appId/review/:linkId" element={<IndependentReview />} />
  <Route path="/suite-jobs/:jobId" element={<Suites />} />
  <Route path="/suite-installations" element={<Suites />} />
  <Route path="/suite-installations/:installationId" element={<Suites />} />
</>;
const Industries = lazyWithRetry(() => import('./pages/Industries'));
const PackGalleryPage = lazyWithRetry(() => import('./pages/PackGalleryPage'));
const PackDetailPage = lazyWithRetry(() => import('./pages/PackDetailPage'));
const DatabaseImportPage = lazyWithRetry(() => import('./pages/DatabaseImportPage'));
const AiSetupPage = lazyWithRetry(() => import('./pages/AiSetupPage'));
const Docs = lazyWithRetry(() => import('./pages/Docs').then(m => ({ default: m.Docs })));
// Aokie setup guide — the landing "Explore Aokie" CTA's tutorial page (public).
const AokieGuidePage = lazyWithRetry(() => import('./pages/AokieGuidePage').then(m => ({ default: m.AokieGuidePage })));

// OAuth 2.1 consent page for external AI connectors (Claude / ChatGPT paste <origin>/api/mcp;
// their browser opens this page to approve access). Registered in EVERY router branch: signed-out
// (it forwards to /login?redirect=… and returns), demo, and authed.
const OAuthAuthorize = lazyWithRetry(() => import('./pages/OAuthAuthorize').then(m => ({ default: m.OAuthAuthorize })));
const OAuthDeviceApprove = lazyWithRetry(() => import('./pages/OAuthDeviceApprove').then(m => ({ default: m.OAuthDeviceApprove })));

/**
 * Error boundary that auto-resets when the user navigates to a different page. The key remounts
 * everything under it, so the addresses inside one page (a SoftN app's sections) share a key.
 */
function RouteErrorBoundary({ children }: { children: React.ReactNode }) {
  const location = useLocation();
  const launchHost = React.useMemo(() => getLaunchHost(), []);
  const boundaryKey = React.useMemo(() => {
    if (launchHost) {
      const clean = location.pathname.toLowerCase().replace(/\/+$/, '') || '/';
      const reserved =
        ['/login', '/signup', '/forgot-password', '/reset-password', '/accept-invite', '/privacy', '/terms', '/sign-in/complete'].includes(clean)
        || clean.startsWith('/form/')
        || clean.startsWith('/app/');
      if (!reserved) return `domain:${launchHost}`;
    }
    return pagePlace(location.pathname);
  }, [launchHost, location.pathname]);
  return (
    <ErrorBoundary key={boundaryKey}>
      {children}
    </ErrorBoundary>
  );
}

function LoadingFallback() {
  return (
    <div className="min-h-screen flex items-center justify-center bg-gray-50 dark:bg-slate-950 transition-colors">
      <div className="animate-spin rounded-full h-8 w-8 border-b-2 border-primary-600" role="status" aria-label="Loading" />
    </div>
  );
}

/**
 * Whether the site's own "/" is the landing page whatever the session check answers: this browser
 * keeps no account, or the demo's, and has no session's CSRF cookie, which is set and cleared with
 * the session's own. Wrong only where that cookie can't be read (an API on another domain) and the
 * kept account was cleared: the landing page then gives way to Home when the answer comes.
 */
function opensOnLanding(): boolean {
  if (getLaunchHost()) return false;
  const user = useAuthStore.getState().user;
  return user ? !!user.isDemo : readCsrfToken() === null;
}

/** Ask for the page this visit opens on now, beside the session check, and not once it has answered. */
function startFirstPage(): void {
  const path = window.location.pathname;
  if ((path !== '/' && path !== '/dashboard') || getLaunchHost()) return;
  // The check first: over HTTP/1.1 it would stand in line behind every file asked for below.
  void useAuthStore.getState().initialize();
  const parts: (() => Promise<unknown>)[] = path === '/' && opensOnLanding() ? [loadLanding] : [loadAppShell, loadDashboard];
  // A part that fails to load is asked for again, and reported, by the page that needs it.
  for (const part of parts) part().catch(() => {});
}
startFirstPage();

function AppInitializer({ children }: { children: React.ReactNode }) {
  const initializeAuth = useAuthStore((state) => state.initialize);
  const initializeForms = useFormStore((state) => state.initialize);
  const isAuthInitialized = useAuthStore((state) => state.isInitialized);
  const user = useAuthStore((state) => state.user);
  const theme = useUIStore((state) => state.theme);
  const { pathname } = useLocation();
  const [landingFirst] = useState(opensOnLanding);

  useEffect(() => {
    // Sync theme with HTML document
    if (theme === 'dark') {
      document.documentElement.classList.add('dark');
    } else {
      document.documentElement.classList.remove('dark');
    }
  }, [theme]);

  // Step 1: Check for an existing session (runs once on mount)
  useEffect(() => {
    initializeAuth();
  }, [initializeAuth]);

  // Step 2: After auth resolves (or user logs in/out), sync all data stores.
  // Reads storageMode directly from the store to avoid stale closure values.
  useEffect(() => {
    if (!isAuthInitialized) return;

    if (user) {
      // Signed in on an app's own domain: the session opens that app alone, and the forms
      // and apps of an account are out of its reach.
      if (user.domainSession) return;
      // User is authenticated — load their data
      const mode = useFormStore.getState().storageMode;
      let explicitMode: string | null = null;
      try { explicitMode = localStorage.getItem('formlogic_storage_mode'); } catch { /* private browsing */ }

      if (mode !== 'api' && !explicitMode) {
        // Default signed-in users to CLOUD storage so server-backed features
        // (onSubmit scripts, responses, analytics) work without a manual toggle.
        // Logout clears the mode preference, so a fresh login lands here; an
        // explicit in-session choice (explicitMode set) is respected and skips
        // this. Sync any local forms to the account FIRST — switching to 'api'
        // zeroes the local snapshot — then switch (setStorageMode re-initializes
        // from the server). On sync failure, stay local so nothing is lost.
        void (async () => {
          try {
            const result = await useFormStore.getState().syncToApi();
            if (result.success) {
              if (result.conflicts.length > 0) {
                // Forms changed both offline and in the cloud — let the user choose; the dialog
                // finishes the switch to cloud once resolved.
                useFormStore.getState().setSyncConflicts(result.conflicts, true);
              } else {
                useFormStore.getState().setStorageMode('api');
              }
              return;
            }
          } catch { /* fall through to local init */ }
          if (!useFormStore.getState().isInitialized) initializeForms();
        })();
      } else if (mode === 'api') {
        // Cloud mode: always re-fetch from the server
        useFormStore.setState({ isInitialized: false });
        initializeForms();
      } else if (!useFormStore.getState().isInitialized) {
        // Local mode (explicit choice): initialize from localStorage
        initializeForms();
      }
      // Apps are always server-backed — refresh after login
      useAppStore.getState().fetchApps();
    } else {
      // Not authenticated — clear user-specific data to prevent leakage
      const mode = useFormStore.getState().storageMode;
      if (mode === 'api') {
        // Can't reach API without auth — show empty state
        useFormStore.setState({ forms: [], isInitialized: true, isLoading: false });
      } else if (!useFormStore.getState().isInitialized) {
        // Local mode: load whatever is in localStorage
        initializeForms();
      }
      // Clear server-backed stores
      useAppStore.setState({ apps: [], activeAppId: null });
    }
  // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [isAuthInitialized, user?.id, initializeForms]);

  // Nothing that belongs to an account is drawn before the session is confirmed. The landing page
  // holds nothing of the kind, so a visitor does not wait for the answer. Only there: signing in
  // while the check is still out would leave its answer, and with it `isInitialized`, unread.
  if (!isAuthInitialized && !(landingFirst && pathname === '/')) {
    return <LoadingFallback />;
  }

  return <>{children}</>;
}

function AuthRedirector() {
  const user = useAuthStore((state) => state.user);
  const isInitialized = useAuthStore((state) => state.isInitialized);
  const navigate = useNavigate();
  const location = useLocation();
  const wasAuthed = useRef(false);

  useEffect(() => {
    if (!isInitialized) return;
    const justLoggedOut = wasAuthed.current && !user;
    wasAuthed.current = !!user;
    if (justLoggedOut && !isPublicPath(location.pathname)) {
      navigate('/', { replace: true });
    }
  }, [user, isInitialized, location.pathname, navigate]);

  return null;
}

// Landing cards open a new tab immediately. Limit its destination to a single
// app slug, both for a new demo session and when one already exists.
function demoDestination(search: string) {
  const slug = new URLSearchParams(search).get('app');
  return slug && /^[a-z0-9][a-z0-9_-]*$/i.test(slug) ? '/app/' + slug : '/dashboard';
}

function DemoEntry() {
  const destination = demoDestination(useLocation().search);
  const navigate = useNavigate();
  const [failed, setFailed] = useState<string | null>(null);
  const startDemo = useAuthStore((state) => state.startDemo);
  const attempt = useRef<ReturnType<typeof startDemo> | null>(null);
  useEffect(() => {
    let cancelled = false;
    // Effect replays and changes to the destination share one sign-in for this visit.
    attempt.current ??= startDemo();
    void attempt.current.then((res) => {
      if (cancelled) return;
      if (res.success) {
        navigate(destination, { replace: true });
      } else {
        setFailed(res.error || 'The live demo is not available right now.');
      }
    });
    return () => { cancelled = true; };
  }, [navigate, destination, startDemo]);
  if (failed) {
    return (
      <div className="min-h-screen flex items-center justify-center bg-gray-50 p-6 text-center dark:bg-slate-950">
        <div className="max-w-sm space-y-3">
          <h1 className="text-xl font-semibold text-gray-900 dark:text-white">Could not start the demo</h1>
          <p role="alert" className="text-sm text-gray-600 dark:text-slate-400">{failed}</p>
          <p className="text-sm text-gray-600 dark:text-slate-400">
            You can still add job notes and explore charts in the Field Ops example. Changes stay in this tab.
          </p>
          <button
            type="button"
            onClick={() => navigate('/#sample', { replace: true })}
            className="block mx-auto cursor-pointer rounded-xl bg-violet-700 px-5 py-3 text-sm font-semibold text-white hover:bg-violet-800"
          >
            Try Field Ops
          </button>
          <button
            type="button"
            onClick={() => navigate('/', { replace: true })}
            className="cursor-pointer text-sm font-semibold text-primary-600 hover:underline dark:text-primary-400"
          >
            Back to home
          </button>
        </div>
      </div>
    );
  }
  return <LoadingFallback />;
}

/** Return to the linked workspace or approval page after signing in. */
function SignInFirst() {
  const location = useLocation();
  return <Navigate to={`/login?redirect=${encodeURIComponent(location.pathname + location.search + location.hash)}`} replace />;
}

/** Older bookmarks and chat links can include an encoded table name, filters and a fragment. */
function LegacyAppAddress() {
  const { pathname, search, hash, state } = useLocation();
  const current = pathname.replace(/^(\/apps\/[^/]+)\/softn(?=\/|$)/i, '$1/web')
    .replace(/^\/softn-directory\/approve\//i, '/app-directory/approve/');
  return <Navigate replace to={{ pathname: current, search, hash }} state={state} />;
}

// The sign-in guard and both workspace layouts match the same bookmarks.
const workspacePages = <>
  <Route path="/forms" element={<FormsList />} />
  <Route path="/import" element={<DatabaseImportPage />} />
  <Route path="/settings" element={<Settings />} />
  <Route path="/flows" element={<FlowsWorkspace />} />
  <Route path="/diagrams/all" element={<DiagramsIndex />} />
  <Route path="/diagrams/:diagramId" element={<DiagramPage />} />
  <Route path="/billing" element={<Billing />} />
  <Route element={<ResponseWorkspace />}>
    <Route path="/analytics/:formId" element={<FormAnalytics />} />
    <Route path="/responses/:formId" element={<FormResponses />} />
    <Route path="/responses/:formId/:responseId" element={<FormResponseView />} />
  </Route>
  <Route path="/apps" element={<AppsDashboard />} />
  <Route path="/apps/new" element={<AppCreateStart />} />
  <Route path="/apps/:appId/web/*" element={<SoftnAppWorkspace />} />
  <Route path="/apps/:appId/softn/*" element={<LegacyAppAddress />} />
  <Route path="/apps/:appId/studio/:step?" element={<AppStudio />} />
  <Route element={<AppManagementPages />}>
    <Route path="/apps/:appId/settings" element={<AppSettingsPage />} />
    <Route path="/apps/:appId/forms" element={<AppFormManager />} />
    <Route path="/apps/:appId/users" element={<AppUserManager />} />
    <Route path="/apps/:appId/roles" element={<AppRoleEditor />} />
    <Route path="/apps/:appId/relations" element={<AppRelationsManager />} />
    <Route path="/apps/:appId/records" element={<AppRecords />} />
    <Route path="/apps/:appId/deploy" element={<AppDeploySettings />} />
  </Route>
</>;

const editorPages = <Route element={<main><Outlet /></main>}>
  <Route path="/builder/:formId" element={<FormBuilder />} />
  <Route path="/preview/:formId" element={<FormPreview />} />
  <Route path="/forms/:formId/screen" element={<CustomScreenPlay />} />
  <Route path="/forms/:formId/screen/edit" element={<CustomScreenStudio />} />
  <Route path="/apps/:appId/home/edit" element={<AppHomeStudio />} />
</Route>;

function AppRoutes() {
  const { search } = useLocation();
  const user = useAuthStore((state) => state.user);

  // Signed-out visitors get the public marketing site (landing + marketplace + docs/legal), plus the
  // public /app runtime and shared form links.
  if (!user) {
    return (
      <Routes>
        <Route path="/" element={<Landing />} />
        <Route path="/demo" element={<DemoEntry />} />
        <Route path="/dashboard" element={<DemoEntry />} />
        <Route path="/login" element={<Login />} />
        <Route path="/signup" element={<Signup />} />
        <Route path="/connect-ai" element={<Navigate to="/login?redirect=%2Fconnect-ai" replace />} />
        <Route path="/forgot-password" element={<ForgotPassword />} />
        <Route path="/reset-password" element={<ResetPassword />} />
        {/* App invitation acceptance (prompts sign-in if needed) */}
        <Route path="/accept-invite" element={<AcceptInvite />} />
        {/* OAuth consent for external AI connectors (sends signed-out visitors through login) */}
        <Route path="/oauth/authorize" element={<OAuthAuthorize />} />
        <Route path="/oauth/device" element={<OAuthDeviceApprove />} />
        {/* Signing in to an app on its own domain (the same way through login) */}
        <Route path="/sign-in/domain" element={<AppDomainSignIn />} />
        {/* A pass an app requires, met on its plugin's page on this site (it sends signed-out visitors through login) */}
        <Route path="/plugins/:plugin/verify" element={<PluginVerifyPage />} />
        {/* An agent's link to a draft for the SoftN directory: its owner signs in first */}
        <Route path="/app-directory/approve/:draftId" element={<SignInFirst />} />
        <Route path="/softn-directory/approve/:draftId" element={<LegacyAppAddress />} />
        <Route element={<SignInFirst />}>
          {workspacePages}
          {editorPages}
        </Route>
        <Route element={<SignInFirst />}>{suiteWorkspaces}</Route>
        <Route path="/diagrams" element={<SignInFirst />} />
        <Route path="/trash" element={<SignInFirst />} />
        {/* Public form response route - accessible without auth */}
        <Route path="/form/:formId" element={<FormResponse />} />
        {/* Pack marketplace (public) */}
        <Route path="/industries" element={<Industries />} />
          <Route path="/industries/:industry" element={<Industries />} />
          {suiteCatalogue}
          <Route path="/packs" element={<PackGalleryPage />} />
        <Route path="/packs/:slug" element={<PackDetailPage />} />
        {/* Docs (public) */}
        <Route path="/docs" element={<Docs />} />
        <Route path="/ai-setup" element={<AiSetupPage />} />
        {/* Aokie setup guide (public marketing tutorial) */}
        <Route path="/aokie" element={<AokieGuidePage />} />
        {/* Legal (public) */}
        <Route path="/privacy" element={<LegalPage type="privacy" />} />
        <Route path="/terms" element={<LegalPage type="terms" />} />
        {/* Native-runtime App Link fallback: if the app isn't installed to intercept
            https://…/open/app/:slug, degrade to the web app. */}
        <Route path="/open/app/:appSlug/*" element={<OpenInApp />} />
        {/* Device connector check (phone abilities) — works in browser + native runtime */}
        <Route path="/device-check" element={<DeviceCheck />} />
        {/* Platform-aware app download page — the launch-page "Get the app" fallback (FL-NATIVE-001) */}
        <Route path="/download" element={<DownloadPage />} />
        {/* App runtime - accessible with platform auth */}
        <Route path="/app/:appSlug/native/*" element={<NativeAppPage />} />
        <Route path="/app/:appSlug/project" element={<HostedAppPage />} />
        <Route path="/app/:appSlug/*" element={<AppRuntimeRoot />} />
        {/* 404 catch-all */}
        <Route path="*" element={<NotFound />} />
      </Routes>
    );
  }

  // The shared Demo account explores the whole FormLogic platform (read-only, "the actual app"), but
  // the marketing landing must stay at "/" so refreshing it doesn't auto-open the app — the visitor
  // enters the platform only via a live-demo link. So "/" = Landing (no shell), the platform
  // Dashboard lives at "/dashboard", and login/signup render the real forms (they leave the demo
  // first). Everything else mirrors the authenticated table below.
  if (user.isDemo) {
    return (
      <Routes>
        {/* Marketing landing stays at "/" for the demo so a refresh is landing, not the app */}
        <Route path="/" element={<Landing />} />
        <Route path="/demo" element={<Navigate to={demoDestination(search)} replace />} />
        {/* Leaving the demo for a real account (Login/Signup log the demo out, then show the form) */}
        <Route path="/login" element={<Login />} />
        <Route path="/signup" element={<Signup />} />
        <Route path="/connect-ai" element={<Navigate to="/login?redirect=%2Fconnect-ai" replace />} />
        <Route path="/app-directory/approve/:draftId" element={<SignInFirst />} />
        <Route path="/softn-directory/approve/:draftId" element={<LegacyAppAddress />} />
        <Route path="/forgot-password" element={<ForgotPassword />} />
        <Route path="/reset-password" element={<ResetPassword />} />

        <Route path="/suite-handoffs/:id" element={<SignInFirst />} />

        {/* The FormLogic platform — Dashboard at /dashboard because "/" is the landing */}
        <Route element={<AppShell />}>
          <Route path="/industries" element={<Industries />} />
          <Route path="/industries/:industry" element={<Industries />} />
          {suiteCatalogue}
          <Route path="/packs" element={<PackGalleryPage />} />
          <Route path="/packs/:slug" element={<PackDetailPage />} />
          <Route path="/dashboard" element={<Dashboard />} />
          {workspacePages}
          {/* Diagrams work in the demo too: sketches are demolocal_ blueprints stored in
              THIS browser (api.ts demo overlay → lib/demoLocal.ts mini gateway) — the
              server stays read-only. Undo/proposals/materialise refuse honestly. */}
          <Route path="/diagrams" element={<DiagramsIndex />} />
        </Route>

        {editorPages}

        {/* Public content (same as signed-out) */}
        <Route path="/accept-invite" element={<AcceptInvite />} />
        <Route path="/oauth/authorize" element={<OAuthAuthorize />} />
        <Route path="/oauth/device" element={<OAuthDeviceApprove />} />
        <Route path="/sign-in/domain" element={<SignInFirst />} />
        <Route path="/plugins/:plugin/verify" element={<SignInFirst />} />

        <Route path="/docs" element={<Docs />} />
        <Route path="/ai-setup" element={<AiSetupPage />} />
        <Route path="/aokie" element={<AokieGuidePage />} />
        <Route path="/privacy" element={<LegalPage type="privacy" />} />
        <Route path="/terms" element={<LegalPage type="terms" />} />
        <Route path="/form/:formId" element={<FormResponse />} />
        <Route path="/open/app/:appSlug/*" element={<OpenInApp />} />
        <Route path="/device-check" element={<DeviceCheck />} />
        <Route path="/download" element={<DownloadPage />} />
        <Route path="/app/:appSlug/native/*" element={<NativeAppPage />} />
        <Route path="/app/:appSlug/project" element={<HostedAppPage />} />
        <Route path="/app/:appSlug/*" element={<AppRuntimeRoot />} />

        {/* 404 catch-all */}
        <Route path="*" element={<NotFound />} />
      </Routes>
    );
  }

  // Show app when authenticated
  return (
    <Routes>
      {/* Main app routes with sidebar */}
      <Route element={<AppShell />}>
          <Route path="/industries" element={<Industries />} />
          <Route path="/industries/:industry" element={<Industries />} />
          {suiteCatalogue}
          <Route path="/packs" element={<PackGalleryPage />} />
          <Route path="/packs/:slug" element={<PackDetailPage />} />
        {suiteWorkspaces}
        <Route path="/" element={<Dashboard />} />
        <Route path="/dashboard" element={<Navigate to="/" replace />} />
        <Route path="/demo" element={<Navigate to="/" replace />} />
        {workspacePages}
        {/* §11B O2: the Connect-your-AI wizard (three doors, skip always visible). */}
        <Route path="/connect-ai" element={<ConnectAiWizard />} />
        {/* Diagrams (extensible-flows §11A): the user-facing Blueprint surface — authenticated
            accounts only (no demo overlay). /blueprints kept as a compatibility redirect. */}
        <Route path="/diagrams" element={<DiagramsEntry />} />
        <Route path="/blueprints" element={<Navigate to="/diagrams" replace />} />
        <Route path="/trash" element={<TrashPage />} />
        {/* Doctor now lives inside the admin panel (server-side admin-gated too) */}
        <Route path="/doctor" element={<Navigate to="/admin/doctor" replace />} />
        {/* Platform admin panel (AdminLayout redirects non-admins; the API enforces it) */}
        <Route path="/admin" element={<AdminLayout />}>
          <Route index element={<AdminOverview />} />
          <Route path="users" element={<AdminUsers />} />
          <Route path="users/:userId" element={<AdminUserDetail />} />
          <Route path="platform" element={<AdminPlatform />} />
          <Route path="upgrade" element={<AdminUpgrade />} />
          <Route path="activity" element={<AdminActivity />} />
          <Route path="doctor" element={<AdminDoctor />} />
        </Route>
        {/* An agent's draft for the public SoftN directory, published only when its owner approves here */}
        <Route path="/app-directory/approve/:draftId" element={<SoftnDirectoryApprove />} />
        <Route path="/softn-directory/approve/:draftId" element={<LegacyAppAddress />} />
      </Route>

      {/* Redirect authenticated users from auth pages: on to the page that sent them there
          (?redirect=, e.g. an OAuth consent), where Login is navigating too, else home */}
      <Route path="/login" element={<SignedInRedirect />} />
      <Route path="/signup" element={<SignedInRedirect />} />
      {/* App invitation acceptance (logged-in users) */}
      <Route path="/accept-invite" element={<AcceptInvite />} />
      {/* OAuth consent for external AI connectors (full screen, no shell) */}
      <Route path="/oauth/authorize" element={<OAuthAuthorize />} />
      <Route path="/oauth/device" element={<OAuthDeviceApprove />} />
      {/* Continuing to an app on its own domain (full screen, no shell) */}
      <Route path="/sign-in/domain" element={<AppDomainSignIn />} />
      {/* A pass an app requires, met on its plugin's page on this site and never on an app's own domain (full screen, no shell) */}
      <Route path="/plugins/:plugin/verify" element={<PluginVerifyPage />} />
      {/* Logged-in users shouldn't reach password reset; send them home */}
      <Route path="/forgot-password" element={<Navigate to="/" replace />} />
      <Route path="/reset-password" element={<Navigate to="/" replace />} />

      {editorPages}

      {/* Platform-admin ACTING routes (full screen): the same owner UIs pointed at
          another user's account via the /admin/users/{ownerId} API mirror. There is
          deliberately NO records/responses/analytics route here — records shows
          counters only, and the API layer refuses record-data endpoints. */}
      <Route path="/admin/apps/:appId" element={<AdminActingBoundary kind="app" />}>
        <Route path="settings" element={<AppSettingsPage />} />
        <Route path="forms" element={<AppFormManager />} />
        <Route path="users" element={<AppUserManager />} />
        <Route path="roles" element={<AppRoleEditor />} />
        <Route path="relations" element={<AppRelationsManager />} />
        <Route path="deploy" element={<AppDeploySettings />} />
        <Route path="records" element={<AdminRecordCounts />} />
        <Route path="home/edit" element={<AppHomeStudio />} />
      </Route>
      <Route path="/admin/builder/:formId" element={<AdminActingBoundary kind="form"><FormBuilder /></AdminActingBoundary>} />
      <Route path="/admin/preview/:formId" element={<AdminActingBoundary kind="form"><FormPreview /></AdminActingBoundary>} />
      <Route path="/admin/forms/:formId/screen/edit" element={<AdminActingBoundary kind="form"><CustomScreenStudio /></AdminActingBoundary>} />
      <Route path="/admin/users/:userId/flows" element={<AdminActingBoundary kind="user"><FlowsWorkspace /></AdminActingBoundary>} />
      <Route path="/admin/users/:userId/trash" element={<AdminActingBoundary kind="user"><TrashPage /></AdminActingBoundary>} />

      {/* Docs */}
      <Route path="/docs" element={<Docs />} />
        <Route path="/ai-setup" element={<AiSetupPage />} />

      {/* Aokie setup guide (public marketing tutorial) */}
      <Route path="/aokie" element={<AokieGuidePage />} />

      {/* Legal (full screen) */}
      <Route path="/privacy" element={<LegalPage type="privacy" />} />
      <Route path="/terms" element={<LegalPage type="terms" />} />

      {/* Public form response route */}
      <Route path="/form/:formId" element={<FormResponse />} />

      {/* Native-runtime App Link fallback (see signed-out block). */}
      <Route path="/open/app/:appSlug/*" element={<OpenInApp />} />
      <Route path="/device-check" element={<DeviceCheck />} />
      <Route path="/download" element={<DownloadPage />} />
      {/* App runtime (full screen, separate layout) */}
      <Route path="/app/:appSlug/native/*" element={<NativeAppPage />} />
        <Route path="/app/:appSlug/project" element={<HostedAppPage />} />
      <Route path="/app/:appSlug/*" element={<AppRuntimeRoot />} />

      {/* 404 catch-all */}
      <Route path="*" element={<NotFound />} />
    </Routes>
  );
}

/**
 * The host to render a custom-domain launch page for, or null on the FormLogic
 * platform host. `?__flhost=<domain>` is a dev override so the launch surface is
 * testable on formlogic.local without real DNS. Local hosts only: a domain's app
 * now opens in place, and a link must not open somebody's app at the site's root.
 */
function getLaunchHost(): string | null {
  try {
    const local = import.meta.env.DEV || /(^|\.)(localhost|local)$|^127\.0\.0\.1$/.test(window.location.hostname);
    const override = local ? new URLSearchParams(window.location.search).get('__flhost') : null;
    if (override) return override.toLowerCase();
    const host = window.location.host;
    return isFormLogicMainHost(host) ? null : host;
  } catch {
    return null;
  }
}

/**
 * Root gate: a customer's custom domain goes through DomainLaunchRouter, which
 * decides what it shows; the platform host renders the normal app.
 */
function RootGate() {
  const launchHost = React.useMemo(() => getLaunchHost(), []);
  // FormLogic's own address keeps its own head, whatever this browser once heard of the host.
  React.useEffect(() => { if (!launchHost) restorePlatformHead(); }, [launchHost]);
  return launchHost ? <DomainLaunchRouter host={launchHost}><AppRoutes /></DomainLaunchRouter> : <AppRoutes />;
}

/** The dialog is loaded with the first conflict, and stays for its own closing. */
function SyncConflictGate() {
  const conflicts = useFormStore((state) => !!state.syncConflicts?.length);
  const [needed, setNeeded] = useState(conflicts);
  if (conflicts && !needed) setNeeded(true);
  return needed ? <React.Suspense fallback={null}><SyncConflictDialog /></React.Suspense> : null;
}

/** Only an administrator loads the confirmation dialog. */
function AdminConfirmGate() {
  const isAdmin = useAuthStore((state) => !!state.user?.isAdmin);
  return isAdmin ? <React.Suspense fallback={null}><AdminConfirmHost /></React.Suspense> : null;
}

export default function App() {
  return (
    <ErrorBoundary>
      <BrowserRouter>
        <AppInitializer>
          <ThemeManager />
          <AuthRedirector />
          <RouteErrorBoundary>
            <React.Suspense fallback={<LoadingFallback />}>
              <RootGate />
            </React.Suspense>
          </RouteErrorBoundary>
          <ToastContainer />
          <SyncConflictGate />
          <AppLocalAccessPrompt />
          <AdminConfirmGate />
          <BotGuideGate />
        </AppInitializer>
      </BrowserRouter>
    </ErrorBoundary>
  );
}

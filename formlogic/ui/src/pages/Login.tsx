import { useDocumentTitle } from '../hooks/useDocumentTitle';
import { useState, useEffect } from 'react';
import { Link, useNavigate, useSearchParams } from 'react-router-dom';
import { useAuthStore } from '../stores/authStore';
import { Input } from '../components/ui/Input';
import { PasswordInput } from '../components/ui/PasswordInput';
import { Mail, Lock, ShieldCheck, ArrowLeft, Play } from 'lucide-react';
import { usePublicConfig } from '../hooks/usePublicConfig';
import { signInDestination } from '../lib/authRedirect';
import { useAppWelcome } from '../hooks/useAppWelcome';
import { AuthError, AuthLayout, AuthSubmit } from '../components/auth/AuthLayout';

export function Login() {
  useDocumentTitle('Sign in');
  const [email, setEmail] = useState('');
  const [password, setPassword] = useState('');
  const [localError, setLocalError] = useState<string | null>(null);
  // Two-factor step: set when the password checked out but this browser is
  // unknown — the pending token bridges to POST /auth/mfa/verify.
  const [mfaToken, setMfaToken] = useState<string | null>(null);
  const [mfaCode, setMfaCode] = useState('');
  const [rememberBrowser, setRememberBrowser] = useState(true);
  // For the two-factor lockout escape hatch below.
  const { supportEmail, demoEnabled } = usePublicConfig();

  const navigate = useNavigate();
  const [searchParams] = useSearchParams();
  const { login, verifyMfa, isLoading, error, clearError, user, logout } = useAuthStore();

  // Honor a same-origin redirect target (e.g. accepting an app invitation, an OAuth consent).
  // signInDestination refuses other origins and sign-in pages. Signing in replaces this page
  // in history: once signed in, /login only sends you on (SignedInRedirect, to the same place).
  const dest = signInDestination(searchParams.get('redirect'));
  // Signing in to use an app: the page names it and wears its look (its colours, font and words).
  const welcome = useAppWelcome(dest === '/' ? null : dest);

  useEffect(() => {
    if (!user) return;
    // A demo visitor who lands here wants to sign into a REAL account — leave the demo (clears the
    // shared session) and show the form, instead of bouncing back to the demo landing.
    if (user.isDemo) { logout(); return; }
    navigate(dest, { replace: true });
  }, [user, navigate, dest, logout]);

  useEffect(() => {
    return () => {
      clearError();
    };
  }, [clearError]);

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    setLocalError(null);
    clearError();

    if (!email || !password) {
      setLocalError('Please fill in all required fields');
      return;
    }

    const result = await login(email, password);
    if (result.mfaRequired && result.mfaToken) {
      setPassword('');
      setMfaToken(result.mfaToken);
      setMfaCode('');
      return;
    }
    if (result.success) {
      navigate(dest, { replace: true });
    } else if (result.error) {
      setLocalError(result.error);
    }
  };

  const handleMfaSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    setLocalError(null);
    clearError();
    if (!mfaToken) return;
    if (!mfaCode.trim()) {
      setLocalError('Enter the code from your authenticator app');
      return;
    }
    const result = await verifyMfa(mfaToken, mfaCode.trim(), rememberBrowser);
    if (result.success) {
      navigate(dest, { replace: true });
    } else {
      if (result.error) setLocalError(result.error);
      if ((result.error || '').toLowerCase().includes('expired')) {
        // The 5-minute pending token lapsed — back to the password step.
        setMfaToken(null);
        setMfaCode('');
      }
    }
  };

  const backToPassword = () => {
    setPassword('');
    setMfaToken(null);
    setMfaCode('');
    setLocalError(null);
    clearError();
  };

  const displayError = localError || error;
  const title = welcome ? `Sign in to ${welcome.app.name}` : 'Sign in';

  return (
    <AuthLayout
      mode="login"
      welcome={welcome}
      title={mfaToken ? 'Two-factor code' : title}
      description={mfaToken ? (
        'Enter the 6-digit code from your authenticator app or one of your recovery codes.'
      ) : (
        <>
          {welcome && <>With your FormLogic account. </>}
          Don't have an account?{' '}
          <Link to={dest === '/' ? '/signup' : `/signup?redirect=${encodeURIComponent(dest)}`} className="font-semibold text-primary-700 underline underline-offset-4 transition-colors hover:text-primary-800 dark:text-primary-400 dark:hover:text-primary-300">
            Create one
          </Link>
        </>
      )}
    >
      {mfaToken ? (
        <form key="mfa" onSubmit={handleMfaSubmit} className="space-y-4">
          <AuthError message={displayError} />

          <Input
            label="Verification code"
            type="text"
            inputMode="text"
            value={mfaCode}
            onChange={(e) => setMfaCode(e.target.value)}
            placeholder="123 456"
            leftIcon={<ShieldCheck className="h-4 w-4" />}
            disabled={isLoading}
            autoComplete="one-time-code"
            autoFocus
            required
          />

          <label className="flex items-center gap-2.5 text-sm text-gray-600 dark:text-slate-400 cursor-pointer select-none">
            <input
              type="checkbox"
              checked={rememberBrowser}
              onChange={(e) => setRememberBrowser(e.target.checked)}
              disabled={isLoading}
              className="h-4 w-4 rounded border-gray-300 dark:border-slate-600 text-primary-700 focus:ring-primary-500"
            />
            Remember this browser for 60 days
          </label>

          <AuthSubmit isLoading={isLoading}>Verify</AuthSubmit>

          <button
            type="button"
            onClick={backToPassword}
            className="w-full inline-flex items-center justify-center gap-1.5 text-sm text-gray-500 dark:text-slate-400 hover:text-gray-900 dark:hover:text-white transition-colors cursor-pointer min-h-11"
          >
            <ArrowLeft className="h-3.5 w-3.5" /> Use a different account
          </button>

          {/* Lost phone AND lost recovery codes was a dead end: the only two routes
              offered both need something the person no longer has. An admin CAN
              reset two-factor, so say so rather than leaving them locked out of
              their own business data with nothing to try. */}
          {supportEmail && (
            <p className="pt-1 text-center text-[13px] leading-relaxed text-balance text-gray-600 dark:text-slate-400">
              Lost your phone and your recovery codes?{' '}
              <a
                href={`mailto:${supportEmail}?subject=${encodeURIComponent('Two-factor reset request')}`}
                className="font-medium text-primary-700 underline underline-offset-2 dark:text-primary-400"
              >
                Email {supportEmail}
              </a>{' '}
              from your account email to request a two-factor reset.
            </p>
          )}
        </form>
      ) : (
        <form key="password" onSubmit={handleSubmit} className="space-y-4">
          <AuthError message={displayError} />

          <Input
            label="Email"
            type="email"
            value={email}
            onChange={(e) => setEmail(e.target.value)}
            placeholder="you@company.com"
            leftIcon={<Mail className="h-4 w-4" />}
            disabled={isLoading}
            autoComplete="username"
            required
          />

          <div className="flex flex-col items-end">
            <PasswordInput
              label="Password"
              value={password}
              onChange={(e) => setPassword(e.target.value)}
              placeholder="Your password"
              leftIcon={<Lock className="h-4 w-4" />}
              disabled={isLoading}
              autoComplete="current-password"
              required
            />
            <Link to="/forgot-password" className="inline-flex min-h-11 items-center text-sm text-primary-700 dark:text-primary-400 hover:text-primary-800 dark:hover:text-primary-300 font-medium transition-colors">
              Forgot password?
            </Link>
          </div>

          <AuthSubmit isLoading={isLoading}>Sign in</AuthSubmit>
        </form>
      )}
      {demoEnabled && !mfaToken && !user && !isLoading && dest === '/' && (
        <Link
          to="/demo"
          className="mt-3 flex min-h-12 w-full items-center justify-center gap-2 rounded-xl border border-primary-200 text-sm font-semibold text-primary-700 transition-colors hover:bg-primary-50 dark:border-primary-800 dark:text-primary-300 dark:hover:bg-primary-950"
        >
          <Play className="size-4" aria-hidden="true" /> Try live demo
        </Link>
      )}
    </AuthLayout>
  );
}

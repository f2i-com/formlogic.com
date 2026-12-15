import { useDocumentTitle } from '../hooks/useDocumentTitle';
import { useState, useEffect, useRef } from 'react';
import { Link, useNavigate, useSearchParams } from 'react-router-dom';
import { useAuthStore } from '../stores/authStore';
import { Input } from '../components/ui/Input';
import { PasswordInput } from '../components/ui/PasswordInput';
import { Mail, Lock, User, Sparkles } from 'lucide-react';
import { useBetaMode } from '../hooks/useBetaMode';
import { MIN_PASSWORD_LENGTH, passwordError as getPasswordError } from '../lib/passwordPolicy';
import { signInDestination } from '../lib/authRedirect';
import { useAppWelcome } from '../hooks/useAppWelcome';
import { joiningNote } from '../lib/appWelcome';
import { AuthError, AuthLayout, AuthSubmit } from '../components/auth/AuthLayout';

export function Signup() {
  useDocumentTitle('Create an account');
  const [email, setEmail] = useState('');
  const [password, setPassword] = useState('');
  const [name, setName] = useState('');
  const [confirmPassword, setConfirmPassword] = useState('');
  const [localError, setLocalError] = useState<string | null>(null);
  const [submitted, setSubmitted] = useState(false);
  const passwordField = useRef<HTMLInputElement>(null);
  const confirmationField = useRef<HTMLInputElement>(null);
  const passwordIssue = getPasswordError(password);
  const mismatch = password !== confirmPassword;

  const navigate = useNavigate();
  const [searchParams] = useSearchParams();
  const { register, isLoading, error, clearError, user, logout } = useAuthStore();
  const beta = useBetaMode();

  // Same rule as Login: a same-origin path that is not itself a sign-in page, else home.
  const dest = signInDestination(searchParams.get('redirect'));
  // Signing up to use an app: the page names it and wears its look (its colours, font and words).
  const welcome = useAppWelcome(dest === '/' ? null : dest);
  const joining = welcome ? joiningNote(welcome) : null;

  useEffect(() => {
    if (!user) return;
    // A demo visitor signing up wants a REAL account — leave the demo first, then show the form.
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
    setSubmitted(true);
    setLocalError(null);
    clearError();

    if (!email || !password) {
      setLocalError('Please fill in all required fields');
      return;
    }

    if (passwordIssue || mismatch) {
      (passwordIssue ? passwordField : confirmationField).current?.focus();
      return;
    }

    const result = await register(email, password, name || undefined);
    if (result.success) {
      navigate(dest, { replace: true });
    } else if (result.error) {
      setLocalError(result.error);
    }
  };

  const displayError = localError || error;

  return (
    <AuthLayout
      mode="signup"
      welcome={welcome}
      title={welcome ? `Create an account for ${welcome.app.name}` : 'Create your account'}
      description={
        <>
          {welcome && <>A FormLogic account, which works for this site's other apps too. </>}
          Already have an account?{' '}
          <Link to={dest === '/' ? '/login' : `/login?redirect=${encodeURIComponent(dest)}`} className="font-semibold text-primary-700 underline underline-offset-4 transition-colors hover:text-primary-800 dark:text-primary-400 dark:hover:text-primary-300">
            Sign in
          </Link>
        </>
      }
    >
      {joining && <p className="-mt-4 mb-6 text-sm text-gray-600 dark:text-slate-400">{joining}</p>}
      {beta && (
        <p className="mb-5 flex items-start gap-2 text-sm text-primary-700 dark:text-primary-400">
          <Sparkles className="mt-0.5 size-4 shrink-0" aria-hidden="true" />
          <span><strong>Free public beta</strong> · No card required</span>
        </p>
      )}

      <form onSubmit={handleSubmit} className="space-y-4">
        <AuthError message={displayError} />

        <Input
          label="Name (optional)"
          type="text"
          value={name}
          onChange={(e) => setName(e.target.value)}
          placeholder="Your name"
          leftIcon={<User className="h-4 w-4" />}
          disabled={isLoading}
          autoComplete="name"
        />

        <Input
          label="Email"
          type="email"
          value={email}
          onChange={(e) => setEmail(e.target.value)}
          placeholder="you@company.com"
          leftIcon={<Mail className="h-4 w-4" />}
          disabled={isLoading}
          autoComplete="email"
          required
        />

        <PasswordInput
          ref={passwordField}
          label="Password"
          value={password}
          onChange={(e) => setPassword(e.target.value)}
          placeholder="Choose a password"
          hint={`Use at least ${MIN_PASSWORD_LENGTH} characters.`}
          error={submitted && passwordIssue ? passwordIssue : undefined}
          leftIcon={<Lock className="h-4 w-4" />}
          disabled={isLoading}
          autoComplete="new-password"
          required
        />

        <PasswordInput
          ref={confirmationField}
          label="Confirm password"
          value={confirmPassword}
          onChange={(e) => setConfirmPassword(e.target.value)}
          placeholder="Confirm your password"
          leftIcon={<Lock className="h-4 w-4" />}
          disabled={isLoading}
          autoComplete="new-password"
          error={mismatch && (submitted || confirmPassword) ? 'Passwords do not match' : undefined}
          required
        />

        <AuthSubmit isLoading={isLoading}>Create account</AuthSubmit>

        <p className="text-center text-[13px] leading-relaxed text-balance text-gray-600 dark:text-slate-400">
          By creating an account you agree to the{' '}
          <Link to="/terms" className="font-medium text-primary-700 underline underline-offset-2 dark:text-primary-400">Terms</Link>{' '}
          and{' '}
          <Link to="/privacy" className="font-medium text-primary-700 underline underline-offset-2 dark:text-primary-400">Privacy Policy</Link>.
        </p>
      </form>
    </AuthLayout>
  );
}

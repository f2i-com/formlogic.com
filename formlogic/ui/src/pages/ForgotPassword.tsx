import { useDocumentTitle } from '../hooks/useDocumentTitle';
import { useState } from 'react';
import { Link } from 'react-router-dom';
import { api } from '../lib/api';
import { AuthError, AuthLayout, AuthSubmit } from '../components/auth/AuthLayout';
import { Input } from '../components/ui/Input';
import { Mail } from 'lucide-react';
import { usePublicConfig } from '../hooks/usePublicConfig';

export function ForgotPassword() {
  useDocumentTitle('Password recovery');
  const [email, setEmail] = useState('');
  const [submitting, setSubmitting] = useState(false);
  const [sent, setSent] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const { emailConfigured, supportEmail } = usePublicConfig();

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!email) return;
    setSubmitting(true);
    setError(null);
    // The endpoint always responds success (no account enumeration), so a normal 2xx
    // shows the same confirmation regardless of whether the email exists. A network
    // failure or non-2xx (e.g. rate limited, 5xx) is a distinct transport/status-level
    // failure — it doesn't depend on whether the email exists, so surfacing it doesn't
    // reintroduce enumeration risk. Without this branch the user was told "check your
    // email" even when nothing was ever sent.
    const result = await api.requestPasswordReset(email);
    setSubmitting(false);
    if (result.error) {
      setError(result.error);
      return;
    }
    setSent(true);
  };

  const title = !emailConfigured ? 'Reset your password' : sent ? 'Check your email' : 'Forgot password?';
  const description = !emailConfigured
    ? 'Automatic reset emails are unavailable on this site. Contact support from your account email to request a reset.'
    : sent ? (
      <span role="status">
        If an account exists for <strong className="font-semibold text-gray-900 dark:text-white">{email}</strong>,
        we’ve sent you a reset link. The link expires in 1 hour.
      </span>
    ) : 'Enter the email you use to sign in. We’ll send you a link to reset your password.';

  return (
    <AuthLayout mode="login" welcome={null} title={title} description={description}>
      {!emailConfigured ? (
        <a
          href={`mailto:${supportEmail}?subject=${encodeURIComponent('Password reset request')}`}
          className="flex min-h-12 items-center justify-center gap-2 rounded-lg bg-primary-600 px-4 py-3 text-sm font-medium text-white hover:bg-primary-700 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary-500"
        >
          <Mail className="size-4 shrink-0" aria-hidden="true" />
          <span className="min-w-0">{supportEmail}</span>
        </a>
      ) : sent ? (
        <button type="button" onClick={() => setSent(false)}
          className="flex min-h-11 w-full cursor-pointer items-center justify-center rounded-lg border border-slate-300 text-sm font-medium text-gray-800 hover:bg-slate-50 dark:border-slate-700 dark:text-white dark:hover:bg-slate-800">
          Wrong email? Try again
        </button>
      ) : (
        <form onSubmit={handleSubmit} className="space-y-5">
          <AuthError message={error} />
          <Input
            label="Email"
            type="email"
            value={email}
            onChange={(e) => { setEmail(e.target.value); setError(null); }}
            placeholder="you@company.com"
            leftIcon={<Mail className="size-4" aria-hidden="true" />}
            autoComplete="username"
            autoFocus={!!email}
            disabled={submitting}
            required
          />
          <AuthSubmit isLoading={submitting}>Send reset link</AuthSubmit>
        </form>
      )}
      <Link to="/login" className="mt-2 flex min-h-11 items-center justify-center gap-2 rounded-md text-sm font-medium text-primary-700 hover:underline dark:text-primary-400">
        Back to sign in
      </Link>
    </AuthLayout>
  );
}

export default ForgotPassword;

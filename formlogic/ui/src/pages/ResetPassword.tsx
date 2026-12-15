import { useDocumentTitle } from '../hooks/useDocumentTitle';
import { useRef, useState } from 'react';
import { Link, useSearchParams } from 'react-router-dom';
import { api } from '../lib/api';
import { AuthError, AuthLayout, AuthSubmit } from '../components/auth/AuthLayout';
import { PasswordInput } from '../components/ui/PasswordInput';
import { MIN_PASSWORD_LENGTH } from '../lib/passwordPolicy';
import { Lock, ArrowRight } from 'lucide-react';

export function ResetPassword() {
  useDocumentTitle('Reset password');
  const [searchParams] = useSearchParams();
  const token = searchParams.get('token') || '';

  const [password, setPassword] = useState('');
  const [confirm, setConfirm] = useState('');
  const passwordInput = useRef<HTMLInputElement>(null);
  const confirmInput = useRef<HTMLInputElement>(null);
  const [error, setError] = useState<string | null>(null);
  const [submitting, setSubmitting] = useState(false);
  const [done, setDone] = useState(false);

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    setError(null);
    if (password.length < MIN_PASSWORD_LENGTH) {
      setError(`Password must be at least ${MIN_PASSWORD_LENGTH} characters`);
      passwordInput.current?.focus();
      return;
    }
    if (password !== confirm) {
      confirmInput.current?.focus();
      return;
    }
    setSubmitting(true);
    const result = await api.resetPassword(token, password);
    setSubmitting(false);
    if (result.error) {
      setError(result.error);
    } else {
      setDone(true);
    }
  };

  if (!token || done) {
    // Keep the consequences of the reset visible until the user chooses to sign in.
    return (
      <AuthLayout mode="login" welcome={null} title={done ? 'Password reset' : 'Invalid reset link'}
        description={done ? (
          <span role="status">
            Your API keys were turned off and linked apps such as OAIY were signed out.
            Make new keys and connect those apps again after you sign in.
          </span>
        ) : 'This link is incomplete. Request a new reset link and open it from your email.'}>
        <Link to={done ? '/login' : '/forgot-password'}
          className="flex min-h-12 items-center justify-center gap-2 rounded-lg bg-primary-600 px-4 py-3 font-medium text-white hover:bg-primary-700 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary-500">
          {done ? 'Sign in' : 'Request a new link'}<ArrowRight className="size-4" aria-hidden="true" />
        </Link>
      </AuthLayout>
    );
  }

  return (
    <AuthLayout mode="login" welcome={null} title="Set a new password"
      description={`Choose a password with at least ${MIN_PASSWORD_LENGTH} characters.`}>
      <form onSubmit={handleSubmit} className="space-y-4">
        <AuthError message={error} />
        <PasswordInput
          ref={passwordInput}
          label="New password"
          value={password}
          onChange={(e) => { setPassword(e.target.value); setError(null); }}
          placeholder={`At least ${MIN_PASSWORD_LENGTH} characters`}
          leftIcon={<Lock className="size-4" aria-hidden="true" />}
          autoComplete="new-password"
          disabled={submitting}
          required
        />
        <PasswordInput
          ref={confirmInput}
          label="Confirm password"
          value={confirm}
          onChange={(e) => { setConfirm(e.target.value); setError(null); }}
          placeholder="Re-enter your password"
          leftIcon={<Lock className="size-4" aria-hidden="true" />}
          autoComplete="new-password"
          error={confirm && password !== confirm ? 'Passwords do not match' : undefined}
          disabled={submitting}
          required
        />
        <AuthSubmit isLoading={submitting}>Reset password</AuthSubmit>
      </form>
      <Link to="/forgot-password" className="mt-2 flex min-h-11 items-center justify-center rounded-md text-sm font-medium text-primary-700 hover:underline dark:text-primary-400">
        Request a new link
      </Link>
    </AuthLayout>
  );
}

export default ResetPassword;

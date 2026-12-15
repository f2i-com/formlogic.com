import type { ReactNode } from 'react';
import { Link } from 'react-router-dom';
import { AlertCircle, ArrowLeft, ArrowRight } from 'lucide-react';
import { welcomeStyle, type AppWelcome } from '../../lib/appWelcome';
import { AppWelcomeBanner, AppWelcomePanel } from './AppWelcome';
import { Button } from '../ui/Button';
import { LogoMark } from '../ui/Logo';
import './AuthLayout.css';

interface AuthLayoutProps {
  mode: 'login' | 'signup';
  welcome: AppWelcome | null;
  title: string;
  description: ReactNode;
  children: ReactNode;
}

function Brand() {
  return (
    <Link to="/" aria-label="FormLogic home" className="inline-flex min-h-11 items-center gap-2.5 rounded-md text-xl font-bold tracking-tight">
      <LogoMark size={32} />
      FormLogic
    </Link>
  );
}

function BrandPanel({ mode }: Pick<AuthLayoutProps, 'mode'>) {
  return (
    <header className="fl-auth-panel relative hidden w-[46%] flex-col items-center justify-center border-r border-white/10 px-8 py-24 text-white lg:flex">
      <div className="absolute left-10 top-8"><Brand /></div>
      <img
        src="/images/formlogic-stack.svg" width="680" height="560" alt=""
        className="w-full max-w-[min(38rem,55vh)]"
      />
      <div className="mt-6 max-w-sm text-center">
        <p className="text-3xl font-semibold tracking-tight">
          {mode === 'login' ? 'Welcome back' : 'Start with a form'}
        </p>
        <p className="mt-3 text-base leading-relaxed text-balance text-[#babbd3]">
          {mode === 'login'
            ? 'Manage your forms, apps and automations in one workspace.'
            : 'Turn responses into records, build apps around them and automate follow-ups.'}
        </p>
      </div>
    </header>
  );
}

export function AuthLayout({ mode, welcome, title, description, children }: AuthLayoutProps) {
  const split = welcome?.look.layout === 'split';
  return (
    <div
      className={welcome ? 'flex min-h-dvh bg-gray-50 dark:bg-transparent' : 'fl-auth flex min-h-dvh bg-white dark:bg-[#0e0f1d]'}
      style={welcome ? welcomeStyle(welcome.look) : undefined}
    >
      {welcome
        ? split && <AppWelcomePanel welcome={welcome} mode={mode} className="hidden lg:flex lg:w-[45%]" />
        : <BrandPanel mode={mode} />}
      <main className="flex min-w-0 flex-1 items-center justify-center px-5 py-6 sm:p-8">
        <div className="w-full max-w-[408px] [overflow-wrap:anywhere]">
          {welcome ? (
            <AppWelcomeBanner welcome={welcome} mode={mode} className={split ? 'lg:hidden' : undefined} />
          ) : (
            <div className="mb-6 text-gray-900 dark:text-white lg:hidden"><Brand /></div>
          )}
          <h1 className="text-[1.75rem] leading-tight font-bold tracking-tight text-balance text-gray-950 sm:text-[2rem] dark:text-white">
            {title}
          </h1>
          <p className="mt-2 mb-6 text-[15px] leading-relaxed text-gray-600 sm:mb-8 dark:text-slate-400">
            {description}
          </p>
          {children}
          <div className="mt-4 text-center sm:mt-6">
            <Link to="/" className="inline-flex min-h-11 items-center gap-2 rounded-md text-sm text-gray-600 transition-colors hover:text-gray-950 dark:text-slate-400 dark:hover:text-white">
              <ArrowLeft className="size-4" aria-hidden="true" /> Back to home
            </Link>
          </div>
        </div>
      </main>
    </div>
  );
}

export function AuthError({ message }: { message: string | null }) {
  if (!message) return null;
  return (
    <div role="alert" className="flex items-start gap-2.5 rounded-xl border border-red-200 bg-red-50 p-3.5 text-sm text-red-700 dark:border-red-500/20 dark:bg-red-500/10 dark:text-red-300">
      <AlertCircle className="mt-0.5 size-4 shrink-0" aria-hidden="true" />
      <span>{message}</span>
    </div>
  );
}

export function AuthSubmit({ isLoading, children }: { isLoading: boolean; children: string }) {
  return (
    <Button
      type="submit"
      className="min-h-12 w-full transition-colors"
      size="lg"
      isLoading={isLoading}
      rightIcon={<ArrowRight className="size-4" aria-hidden="true" />}
    >
      {children}
    </Button>
  );
}

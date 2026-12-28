import { Component, type ReactNode } from 'react';
import { AlertTriangle, RefreshCw, WifiOff } from 'lucide-react';
import { Button } from './ui/Button';
import { logger } from '../lib/logger';
import { NotKeptOffline } from '../lib/lazyWithRetry';

interface Props {
  children: ReactNode;
  fallback?: ReactNode;
}

interface State {
  hasError: boolean;
  error: Error | null;
}

export class ErrorBoundary extends Component<Props, State> {
  constructor(props: Props) {
    super(props);
    this.state = { hasError: false, error: null };
  }

  static getDerivedStateFromError(error: Error): State {
    return { hasError: true, error };
  }

  componentDidCatch(error: Error, errorInfo: React.ErrorInfo) {
    logger.error('Error caught by boundary:', error, errorInfo);
  }

  // React.lazy keeps its rejected import, so rendering the same tree again can only fail again, and
  // no message tells a stale chunk from anything else in every browser (lib/lazyWithRetry.ts). What
  // was on screen has already gone by the time this card shows.
  handleReload = () => {
    window.location.reload();
  };

  render() {
    if (this.state.hasError) {
      if (this.props.fallback) {
        return this.props.fallback;
      }

      const offline = this.state.error instanceof NotKeptOffline;
      const Mark = offline ? WifiOff : AlertTriangle;
      return (
        <div className="min-h-screen flex items-center justify-center bg-gray-50 dark:bg-slate-950 p-4">
          <div className="max-w-md w-full bg-white dark:bg-slate-900 rounded-xl shadow-lg dark:shadow-slate-900/50 p-8 text-center border border-transparent dark:border-slate-800">
            <div className={offline
              ? 'w-16 h-16 bg-amber-100 dark:bg-amber-500/10 rounded-full flex items-center justify-center mx-auto mb-6'
              : 'w-16 h-16 bg-red-100 dark:bg-red-500/10 rounded-full flex items-center justify-center mx-auto mb-6'}>
              <Mark className={offline ? 'h-8 w-8 text-amber-600 dark:text-amber-400' : 'h-8 w-8 text-red-600 dark:text-red-400'} />
            </div>
            <h1 className="text-xl font-semibold text-gray-900 dark:text-white mb-2">
              {offline ? 'You’re offline' : 'Something went wrong'}
            </h1>
            <p className="text-gray-600 dark:text-slate-400 mb-6">
              {offline
                ? 'This page needs a connection the first time it is opened on this device. Reconnect, then try again.'
                : 'An unexpected error occurred. Please try again or refresh the page.'}
            </p>
            {this.state.error && import.meta.env.DEV && (
              <details className="mb-6 text-left">
                <summary className="text-sm text-gray-500 dark:text-slate-400 cursor-pointer hover:text-gray-700 dark:hover:text-slate-300">
                  Error details
                </summary>
                <pre className="mt-2 p-3 bg-gray-100 dark:bg-slate-800 rounded-lg text-xs text-gray-700 dark:text-slate-300 overflow-auto max-h-32">
                  {this.state.error.message}
                </pre>
              </details>
            )}
            <div className="flex gap-3 justify-center">
              <Button variant="outline" onClick={this.handleReload}>
                Try Again
              </Button>
              <Button onClick={this.handleReload} leftIcon={<RefreshCw className="h-4 w-4" />}>
                Reload Page
              </Button>
            </div>
          </div>
        </div>
      );
    }

    return this.props.children;
  }
}

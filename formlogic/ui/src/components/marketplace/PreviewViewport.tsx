import { useLayoutEffect, useRef, type ReactNode } from 'react';
import { lockBodyScroll, unlockBodyScroll } from '../../lib/scrollLock';
import { cn } from '../../lib/utils';

interface PreviewViewportProps {
  active: boolean;
  name: string;
  onExit: () => void;
  children: ReactNode;
  className?: string;
}

// Putting the existing frame in the browser's top layer escapes the listing's
// grid, transforms and clipping. Moving it into a portal would reload the app.
export function PreviewViewport({ active, name, onExit, children, className }: PreviewViewportProps) {
  const ref = useRef<HTMLDialogElement>(null);

  useLayoutEffect(() => {
    const panel = ref.current!;
    if (!active) {
      panel.open = true;
      return () => { panel.open = false; };
    }

    const trigger = document.activeElement;
    lockBodyScroll();
    if (panel.showModal) panel.showModal();
    else panel.open = true;

    // A software keyboard can shrink the visual viewport without changing
    // 100dvh. Leave pinch zoom under the browser's control.
    const viewport = window.visualViewport;
    const resize = () => {
      const fit = viewport && viewport.scale === 1 && viewport.height > 0;
      panel.style.height = fit ? viewport.height + 'px' : '';
      panel.style.top = fit ? viewport.offsetTop + 'px' : '';
    };
    resize();
    viewport?.addEventListener('resize', resize);
    viewport?.addEventListener('scroll', resize);

    return () => {
      viewport?.removeEventListener('resize', resize);
      viewport?.removeEventListener('scroll', resize);
      panel.style.height = '';
      panel.style.top = '';
      panel.close?.();
      panel.open = false;
      unlockBodyScroll();
      if (trigger instanceof HTMLElement && trigger.isConnected) trigger.focus({ preventScroll: true });
    };
  }, [active]);

  return (
    <dialog ref={ref} role={active ? 'dialog' : 'presentation'} aria-label={active ? name : undefined}
      aria-modal={active || undefined}
      onCancel={event => { event.preventDefault(); if (active) onExit(); }}
      className={cn('m-0 w-full max-w-none max-h-none border-0 bg-transparent p-0 text-inherit',
        active
          ? 'fixed inset-0 z-50 h-dvh overflow-hidden overscroll-none bg-white pt-[env(safe-area-inset-top)] pb-[env(safe-area-inset-bottom)] pl-[env(safe-area-inset-left)] pr-[env(safe-area-inset-right)] backdrop:bg-slate-950 dark:bg-slate-950'
          : cn('static', className)
      )}>
      {children}
    </dialog>
  );
}

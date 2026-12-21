import { NavLink, useNavigate } from 'react-router-dom';
import { Boxes, FileText, LayoutDashboard, MessageCircle, Plus, Workflow } from 'lucide-react';
import { cn } from '../../lib/utils';
import { useAuthStore } from '../../stores/authStore';
import { useUIStore } from '../../stores/uiStore';

function ChatToggle() {
  const open = useUIStore(s => s.chatOpen);
  const minimized = useUIStore(s => s.chatMinimized);
  const visible = open && !minimized;
  function toggle() {
    const { setChatOpen, setChatMinimized } = useUIStore.getState();
    if (!open) setChatOpen(true);
    setChatMinimized(visible);
  }
  return (
    <button type="button" onClick={toggle} aria-expanded={visible}
      aria-label={visible ? 'Minimize chat' : open ? 'Restore chat' : 'Open chat'}
      className="flex min-w-0 flex-1 cursor-pointer flex-col items-center justify-center gap-1 rounded-xl py-2 text-gray-600 aria-expanded:bg-primary-50 aria-expanded:text-primary-700 dark:text-slate-400 dark:aria-expanded:bg-primary-500/10 dark:aria-expanded:text-primary-300">
      <MessageCircle className="size-5" aria-hidden="true" />
      <span className="text-[11px] font-medium">Chat</span>
    </button>
  );
}

/**
 * The bar at the foot of a phone's screen: Home, Forms, Create app, Apps and Automations.
 *
 * Apps is the apps page itself (`/apps`: every app, its search, Create app), as on a wider screen.
 * It opened a side menu of the apps on a phone, a second, smaller list of the same apps with the
 * page one tap further in. It stands lit on any app's own page too.
 */
export function MobileNav({ showChat = false }: { showChat?: boolean }) {
  const navigate = useNavigate();
  const isDemo = useAuthStore((s) => !!s.user?.isDemo);

  // The demo account's Home/Dashboard lives at /dashboard ("/" is its marketing landing).
  const homePath = isDemo ? '/dashboard' : '/';

  const navItems = [
    { path: homePath, icon: LayoutDashboard, label: 'Home' },
    { path: '/forms', icon: FileText, label: 'Forms' },
    // App-first: "+" goes straight to Create app (name it → App Studio).
    { action: () => navigate('/apps/new'), icon: Plus, label: 'Create app', isAction: true },
    { path: '/apps', icon: Boxes, label: 'Apps' },
    { path: '/flows', icon: Workflow, label: 'Automations' },
  ];

  return (
    // (named as the sidebar it stands in for on a wider screen; the two are never on screen together)
    <nav data-bot-showcase="sidebar-nav" aria-label="Workspace" className="fixed bottom-0 left-0 right-0 z-50 border-t border-gray-100 bg-white/95 backdrop-blur-xl safe-area-bottom dark:border-white/10 dark:bg-slate-900/90 md:hidden">
      <div className="flex h-16 items-center px-1">
        {navItems.map((item) => {
          if (item.isAction) {
            return (
              <button
                type="button"
                key={item.label}
                onClick={item.action}
                aria-label="Create app"
                className={cn('group flex min-w-0 flex-1 cursor-pointer flex-col items-center justify-center py-2', !showChat && '-mt-6')}
              >
                <span className={cn('flex items-center justify-center rounded-full border-white bg-gradient-to-br from-primary-500 to-primary-600 shadow-lg shadow-primary-500/30 transition-transform duration-200 group-hover:scale-105 group-active:scale-95 dark:border-slate-950 dark:shadow-primary-500/40', showChat ? 'size-10' : 'size-14 border-4')}>
                  <item.icon className="h-6 w-6 text-primary-foreground" />
                </span>
              </button>
            );
          }

          return (
            <NavLink
              key={item.path}
              to={item.path!}
              // Home only at its own address; Apps, Forms and Automations on the pages under them too (an app's page is under /apps).
              end={item.path === homePath}
              className={({ isActive }) =>
                cn(
                  'flex min-w-0 flex-1 flex-col items-center justify-center gap-1 rounded-xl px-1 py-2 transition-all duration-200',
                  item.path === '/flows' && 'min-w-[76px]',
                  isActive
                    ? 'bg-primary-50 text-primary-600 dark:bg-primary-500/10 dark:text-primary-400'
                    : 'text-gray-500 hover:text-gray-600 active:bg-gray-100 dark:text-slate-400 dark:hover:text-slate-300 dark:active:bg-slate-800'
                )
              }
            >
              {({ isActive }) => (
                <>
                  <item.icon className={cn('h-5 w-5 transition-transform', isActive && 'scale-110')} />
                  <span className="truncate text-[11px] font-medium">{item.label}</span>
                </>
              )}
            </NavLink>
          );
        })}
        {showChat && <ChatToggle />}
      </div>
    </nav>
  );
}

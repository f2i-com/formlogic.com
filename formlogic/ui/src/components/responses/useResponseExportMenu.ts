import { useEffect, useRef, useState } from 'react';
import { useFloatingPopover } from '../../hooks/useFloatingPopover';

// The menu is portaled outside the header. Move focus into it once it has a
// position, then send it back to the launcher on Escape or keyboard dismissal.
export function useResponseExportMenu() {
  const [exportMenuOpen, setExportMenuOpen] = useState(false);
  const exportRef = useRef<HTMLDivElement>(null);
  const exportMenuRef = useRef<HTMLDivElement>(null);
  const exportPopover = useFloatingPopover(exportMenuOpen, exportRef, {
    width: 288, estimatedHeight: 240, maxHeight: 340, align: 'right',
  });
  const ready = exportMenuOpen && !!exportPopover;

  useEffect(() => {
    if (!ready) return;
    const menu = exportMenuRef.current;
    const launcher = exportRef.current?.querySelector('button');
    if (!menu || !launcher) return;
    const choices = () => Array.from(menu.querySelectorAll<HTMLButtonElement>('[role="menuitem"]:enabled'));
    choices()[0]?.focus();
    const dismiss = (event: Event) => {
      const node = event.target as Node;
      if (!launcher.contains(node) && !menu.contains(node)) setExportMenuOpen(false);
    };
    const handleKey = (event: KeyboardEvent) => {
      if (event.key === 'Escape' || event.key === 'Tab') {
        if (event.key === 'Escape') event.preventDefault();
        launcher.focus();
        setExportMenuOpen(false);
        return;
      }
      const items = choices();
      const at = items.findIndex(item => item === document.activeElement);
      if (!items.length) return;
      let next: number;
      switch (event.key) {
        case 'Home': next = 0; break;
        case 'End': next = items.length - 1; break;
        case 'ArrowUp': next = (at - 1 + items.length) % items.length; break;
        case 'ArrowDown': next = (at + 1) % items.length; break;
        default: return;
      }
      event.preventDefault();
      items[next].focus();
    };
    document.addEventListener('pointerdown', dismiss);
    document.addEventListener('focusin', dismiss);
    document.addEventListener('keydown', handleKey);
    return () => {
      document.removeEventListener('pointerdown', dismiss);
      document.removeEventListener('focusin', dismiss);
      document.removeEventListener('keydown', handleKey);
    };
  }, [ready]);

  return { exportRef, exportMenuRef, exportMenuOpen, setExportMenuOpen, exportPopover };
}

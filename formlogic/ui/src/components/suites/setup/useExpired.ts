import { useEffect, useState } from 'react';

export function useExpired(expires: number) {
  const [expired, setExpired] = useState(() => expires * 1000 <= Date.now());
  useEffect(() => {
    const ms = expires * 1000 - Date.now();
    const timer = window.setTimeout(() => setExpired(true), Math.max(0, ms));
    return () => window.clearTimeout(timer);
  }, [expires]);
  return expired;
}

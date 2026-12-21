import type { ConnectorAssignment, ConnectorAssignments } from './api';
import { parseServerDate } from './utils';

type Connection = { id: string; aiOnly?: boolean };

export function desktopRoute(data: ConnectorAssignments, assigned: ConnectorAssignment | undefined, links: Connection[] | undefined, now: number) {
  const warn = (message: string) => ({ message, freshUntil: 0 });
  if (!data.desktops.length) return warn('No linked desktops. In OAIY Desktop, open Connections and link this FormLogic account.');
  // The assignments endpoint omits the AI-only flag. Those servers cannot run connector commands.
  if (!links) return warn('Could not verify which linked desktops can run commands. Check Linked desktops and try again.');
  const eligible = new Set(links.filter(link => !link.aiOnly).map(link => link.id));
  const desktops = data.desktops.map(item => ({
    ...item, freshUntil: item.lastSeenAt ? parseServerDate(item.lastSeenAt).getTime() + 90_000 : 0,
  }));
  if (assigned?.desktopConnectionId) {
    const pinned = desktops.find(d => d.id === assigned.desktopConnectionId);
    if (!pinned || !eligible.has(pinned.id)) return warn('The pinned desktop is missing or linked for AI only. Choose a linked OAIY Desktop under Connector routing.');
    return pinned.freshUntil > now
      ? { message: `Commands are pinned to ${pinned.deviceName}. Its heartbeat is recent.`, freshUntil: pinned.freshUntil }
      : warn(`The pinned desktop ${pinned.deviceName} is offline. Open OAIY there or change the pin in Connector routing.`);
  }
  const online = desktops.filter(d => eligible.has(d.id) && d.freshUntil > now);
  if (!online.length) return warn('No desktop is online for commands. Open OAIY Desktop and link this account. AI-only connections cannot run Aokie.');
  if (online.length > 1) return warn(`${online.length} desktops are online. Command routing is ambiguous. ${assigned
    ? 'Pin the machine running Aokie in Connector routing.'
    : 'Assign the Aokie connector to an app, then pin the machine in Connector routing.'}`);
  return {
    message: `Commands can route automatically to ${online[0].deviceName}, the only desktop online for commands.`,
    freshUntil: online[0].freshUntil,
  };
}

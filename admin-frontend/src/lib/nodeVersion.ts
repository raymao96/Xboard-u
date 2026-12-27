import type { ServerMachineItem } from '@/api/serverMachine';
import type { ServerNodeItem } from '@/api/serverNode';

// Missing = no version-bearing snapshot. Null = full load from an unversioned client.
export type AgentVersion = string | null | undefined;

const stable = /^v?(\d+)\.(\d+)\.(\d+)$/;

export function displayVersion(value: AgentVersion): AgentVersion {
  if (value == null) return value;
  const version = value.trim();
  return version.replace(stable, 'v$1.$2.$3');
}

export function needsUpgradeCheck(current: AgentVersion, latest: string | undefined): boolean {
  if (current === undefined || !latest) return false;
  const target = stable.exec(latest);
  if (!target) return false;
  const installed = current && stable.exec(current.trim());
  if (!installed) return true;
  for (let i = 1; i <= 3; i++) {
    const diff = BigInt(installed[i]) - BigInt(target[i]);
    if (diff !== 0n) return diff < 0n;
  }
  return false;
}

export function indexMachines(machines: ServerMachineItem[], now: number) {
  return new Map(machines.map((machine) => {
    const online = Boolean(machine.last_seen_at && now - machine.last_seen_at <= 300);
    const version = online ? displayVersion(machine.load_status?.agent_version) : undefined;
    return [machine.id, { ...machine, online, version }];
  }));
}

export function indexNodeVersions(nodes: ServerNodeItem[], machines: ReturnType<typeof indexMachines>) {
  const byId = new Map(nodes.map((node) => [node.id, node]));
  const versions = new Map<number, AgentVersion>();
  for (const node of nodes) {
    if (node.available_status !== 1 && node.available_status !== 2) continue;
    // A bound node never falls back to its own load or to its parent's machine.
    const machineId = node.machine_id || (node.parent_id && byId.get(node.parent_id)?.machine_id);
    versions.set(node.id, machineId
      ? machines.get(machineId)?.version
      : displayVersion(node.load_status?.agent_version));
  }
  return versions;
}

export function missingMachine(nodes: ServerNodeItem[], machines: ServerMachineItem[]): boolean {
  const ids = new Set(machines.map((machine) => machine.id));
  return nodes.some((node) => node.machine_id && !ids.has(node.machine_id));
}

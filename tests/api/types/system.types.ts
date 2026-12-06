import type { PhpVersion } from './php.types';

export interface Ipv4NatMap {
  id?: number;
  local_ip: string;
  public_ip: string;
  created_at?: string;
  updated_at?: string;
}

export interface HostInfo {
  hostname: string | null;
  os: string | null;
  kernel: string | null;
  uptime_seconds: number | null;
  cpu_cores: number | null;
  memory_total_bytes: number | null;
  disk_total_bytes: number | null;
  ipv4: string | null;
}

export type MetricsHistoryRange = '1h' | '24h' | '7d' | '30d';

export interface MetricsHistory {
  data: Record<string, number | string | null>[];
  meta: { range: MetricsHistoryRange; bucket_seconds: number; from: string; to: string };
}

export interface SystemInfo {
  host: HostInfo;
  webserver:
    | string
    | {
        name?: string;
        version?: string;
        slug?: string;
        type?: string;
        metadata?: Record<string, unknown>;
        proxy_server?: string;
        edge_mode?: boolean;
        php_webserver?: string;
        /** Each webserver container of the mode, running or not, then any other the engine still has. */
        servers?: WebserverServer[];
      };
  version: string;
  php_versions?: PhpVersion[];
  default_ipv4?: string | null;
  default_ipv6?: string | null;
  cert_domain?: string | null;
  /** What a project created without `tunnel` is published under (setting default_tunnel); null while unset. */
  default_tunnel?: 'panelalpha' | 'none' | null;
  sites_base_domain?: string | null;
  /** Where a project created with neither `domain` nor `tunnel` is named, best first; the first is the default. */
  project_domain_bases?: ProjectDomainBase[];
  url?: string | null;
  api_url?: string | null;
  /** The certificate `:2011` presents, judged against the host in `url`; null when none is readable. */
  served_certificate?: ServedCertificate | null;
  ipv4_nat_mode?: boolean;
  ipv4_nat_maps?: Ipv4NatMap[];
  latest_webserver_change?: SystemChangeStatus | null;
  latest_update?: SystemChangeStatus | null;
}

export interface WebserverServer {
  role: 'front' | 'edge' | 'internal_proxy' | 'php_webserver';
  service: 'sites-http' | 'sites-proxy' | 'sites-backend';
  slug: string;
  name: string;
  version: string | null;
  /** Whether the host state says this mode runs it. */
  configured: boolean;
  /** Docker's state, `missing` without a container, `unknown` when the containers could not be read. */
  state: string;
  health: string | null;
  started_at: string | null;
  finished_at: string | null;
  exit_code: number | null;
  restart_count: number | null;
  image: string | null;
  ports: { port: number; address: string; purpose: string }[];
}

export interface ProjectDomainBase {
  base: string;
  source: 'sites_base_domain' | 'panelalpha_online' | 'panelalpha_direct' | 'local';
  /** The project is named `<name>-<4 hex>` there, a label bought at create time. */
  suffixed: boolean;
  publicly_resolvable: boolean | null;
}

export interface ServedCertificate {
  names?: string[];
  status?: string;
  issuer?: string;
  self_signed?: boolean;
  chain_trusted?: boolean | null;
  covers_domain?: boolean;
  valid_from?: string | null;
  expires_at?: string | null;
  days_remaining?: number | null;
}

export interface SystemChangeStatus {
  started_at?: number | null;
  finished_at?: number | null;
  pid?: number | null;
  exit_code?: number | null;
  failed?: boolean;
  reason?: string | null;
  tail_stdout?: string | null;
  tail_stderr?: string | null;
  from_version?: string | null;
  to_version?: string | null;
  logs_path?: string | null;
  [key: string]: unknown;
}

export interface SystemMetrics {
  cpu_usage: number;
  memory_usage: number;
  disk_usage: number;
  load_average: number[];
}

export interface UsageLimitPair {
  usage: number;
  maximum: number;
}

export interface UserUsage {
  storage: UsageLimitPair;
  /** Bytes of the project's container logs, rotated files included. `maximum` is null. */
  logs: {
    usage: number;
    maximum: null;
  };
  /** Calendar-month transfer in bytes. `maximum` is null when the project is unlimited. */
  bandwidth: {
    usage: number;
    maximum: number | null;
  };
  addon_domains: UsageLimitPair;
  subdomains: UsageLimitPair;
  ftp_accounts: UsageLimitPair;
  sftp_accounts: UsageLimitPair;
  mysql_databases: UsageLimitPair;
  pgsql_databases: UsageLimitPair;
}

export interface SslConfig {
  issuer: string;
  sites_base_domain: string | null;
  shared_zone: boolean;
  acme_directory_url: string | null;
  acme_email: string | null;
}

export interface EngineCertificateRequest {
  domain?: string | null;
  email?: string | null;
  ip?: string | null;
  staging?: boolean | null;
  force_renewal?: boolean | null;
  skip_dns_check?: boolean | null;
  dry_run?: boolean | null;
}

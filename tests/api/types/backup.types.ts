export type BackupDriver = 'local' | 's3' | 'ftp' | 'ftps' | 'sftp';

export interface BackupContainer {
  id: number;
  name: string;
  driver: BackupDriver;
  location: string;
  has_credentials: boolean;
  /** The store a backup that names none goes to. */
  default?: boolean;
  /** The engine only reads from the store: nothing is written into it or deleted from it. */
  read_only?: boolean;
  created_at?: string;
  updated_at?: string;
}

export interface CreateBackupContainerRequest {
  name: string;
  driver: BackupDriver;
  location: string;
  credentials?: Record<string, unknown> | null;
  read_only?: boolean;
}

export interface UpdateBackupContainerRequest {
  name?: string;
  driver?: BackupDriver;
  location?: string;
  credentials?: Record<string, unknown> | null;
  default?: boolean;
  read_only?: boolean;
}

export interface BackupItem {
  id: number;
  remote_path: string;
  size_bytes: number;
  details: {
    type?: 'files' | 'config' | 'volume' | 'database' | 'manifest';
    name?: string;
    scope?: string;
    sha256?: string;
    docker_name?: string;
  } | null;
}

export interface BackupRecord {
  id: number;
  username: string;
  container_id: number;
  kind?: 'manual' | 'scheduled';
  note?: string | null;
  contents?: { files: boolean; databases: boolean } | null;
  async_status: Record<string, unknown> | null;
  error: string | null;
  size_bytes?: number;
  /** null: plain or no manifest; `{recorded: false}`: written before the engine recorded it, so unknown. */
  encryption?: ManifestEncryption | { recorded: false } | null;
  created_at?: string;
  updated_at?: string;
  container?: BackupContainer;
  items?: BackupItem[];
}

/** A backup a project delete kept (`keep_backups`): the backup, with what its project was. */
export interface KeptBackupRecord extends BackupRecord {
  project_username: string;
  project_deleted_at: string;
  project_kind: 'container' | 'php_hosting' | null;
  expires_at: string | null;
}

/** GET /backup-containers/{container}/templates/{name}. */
export interface BackupTemplate {
  name: string;
  container_id: number;
  size_bytes: number;
  created_at: string | null;
  encryption: ManifestEncryption | null;
  manifest: Record<string, unknown>;
  items_present: string[];
  missing: string[];
}

/** One row of GET /backup-containers/{container}/templates. */
export interface BackupTemplateSummary {
  name: string;
  complete: boolean;
  size_bytes: number;
  encryption: ManifestEncryption | null;
  error?: string;
}

export interface CreateProjectBackupRequest {
  container: string;
  files?: boolean;
  databases?: boolean;
  note?: string | null;
}

export interface RestoreBackupRequest {
  confirm: boolean;
  delete_existing_files?: boolean;
  only?: {
    files?: boolean;
    volumes?: string[];
    databases?: string[];
  };
  exclude?: {
    files?: boolean;
    volumes?: string[];
    databases?: string[];
  };
}

export interface BackupSchedule {
  container_id: number;
  cron: string;
  keep_last: number;
  files: boolean;
  databases: boolean;
  enabled: boolean;
  next_run_at: string | null;
  last_run_at: string | null;
  last_backup_id: number | null;
  last_error: string | null;
}

export interface SetBackupScheduleRequest {
  container: string;
  cron: string;
  keep_last?: number;
  files?: boolean;
  databases?: boolean;
  enabled?: boolean;
}

/** How a manifest's secret values are sealed, and whether this engine holds the key. */
export interface ManifestEncryption {
  cipher: string;
  key_fingerprint: string;
  readable: boolean;
}

/** GET and PUT /system/backup-key, and DELETE /system/backup-key/{fingerprint}. */
export interface BackupKey {
  set: boolean;
  fingerprint: string | null;
  set_at: string | null;
  cipher: string;
  earlier: { fingerprint: string; set_at: string | null }[];
  unreadable: boolean;
}

/** One row of GET /backup-containers/{container}/stored-backups. */
export interface StoredBackupSummary {
  project: string;
  backup: number;
  created_at: string | null;
  kind: string | null;
  contents: { files: boolean; databases: boolean } | null;
  size_bytes: number;
  runtime: string | null;
  encryption: ManifestEncryption | null;
  error?: string;
}

/** GET /backup-containers/{container}/stored-backups/{project}/{backup}. */
export interface StoredBackup extends StoredBackupSummary {
  container_id: number;
  manifest: Record<string, unknown>;
  items_present: string[];
  missing: string[];
  restorable: boolean;
  refusal: { code: string; message: string } | null;
}

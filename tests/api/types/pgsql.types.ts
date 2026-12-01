export interface PgsqlDatabase {
  id?: number;
  database: string;
  /** Bytes on the server; only the list endpoint reports it. */
  size_bytes?: number;
  created_at?: string;
  updated_at?: string;
}

export interface PgsqlUser {
  id?: number;
  user: string;
  /** Databases of the project this user holds any privilege on; only the list endpoint reports it. */
  databases?: string[];
  created_at?: string;
  updated_at?: string;
}

export interface PgsqlServerInfo {
  host: string;
  port: string;
}

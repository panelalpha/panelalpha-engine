import { faker } from '@faker-js/faker';
import { type EngineApi } from '@/clients/engine-api';
import { rand } from '@/helpers/random';
import { registerSecret } from '@/helpers/secret-registry';

export interface PgsqlCredentials {
  /** The prefixed role name the engine created. */
  user: string;
  password: string;
}

/** Creates PostgreSQL databases and users for a test and removes them again. */
export class PgsqlFactory {
  constructor(private api: EngineApi) {}

  /** Creates a database and returns the prefixed name the engine gave it. */
  async createDatabase(username: string, name: string = rand('pdb')): Promise<string> {
    return (await this.api.createPgsqlDatabase(username, name)).data.database;
  }

  /** Creates a user with a fresh password registered for redaction. */
  async createUser(username: string, name: string = rand('pu')): Promise<PgsqlCredentials> {
    const password = this.generatePassword();
    const created = await this.api.createPgsqlUser(username, name, password);
    return { user: created.data.user, password };
  }

  /** Cleanup: a database the test already deleted is not an error. */
  async deleteDatabase(username: string, database: string): Promise<void> {
    await this.deleteQuietly(
      `projects/${username}/pgsql/databases/${encodeURIComponent(database)}`,
      `PostgreSQL database ${database}`
    );
  }

  /** Cleanup: a user the test already deleted is not an error. */
  async deleteUser(username: string, pgsqlUser: string): Promise<void> {
    await this.deleteQuietly(
      `projects/${username}/pgsql/users/${encodeURIComponent(pgsqlUser)}`,
      `PostgreSQL user ${pgsqlUser}`
    );
  }

  /** A password the engine accepts; registered so reports never show it. */
  generatePassword(): string {
    const password = `Pg${faker.string.alphanumeric(14)}9!`;
    registerSecret(password);
    return password;
  }

  private async deleteQuietly(endpoint: string, label: string): Promise<void> {
    const response = await this.api.delete(endpoint);
    const status = response.status();
    if (status !== 200 && status !== 404) {
      const body = await response.text().catch(() => '<unreadable body>');
      throw new Error(`Failed to delete ${label}: HTTP ${status} ${body}`);
    }
  }
}

import {
  type ApiListResponse,
  type ApiResponse,
  type PgsqlDatabase,
  type PgsqlServerInfo,
  type PgsqlUser,
  type TaskSnapshot,
} from '@/types';
import { Timeouts } from '@/config/timeouts';
import { taskIdFromBody, waitForTask } from '@/helpers/task-helpers';
import { EngineApiBase } from '../engine-api-base';

/** PostgreSQL databases, users and privileges of a project: `/projects/{username}/pgsql/...`. */
export class PgsqlApi extends EngineApiBase {
  async listPgsqlDatabases(username: string): Promise<ApiListResponse<PgsqlDatabase>> {
    const response = await this.api.get(`projects/${username}/pgsql/databases`);
    await this.assertStatus(response, 200);
    return response.json();
  }

  /** The engine adds the `<username>_` prefix; the created name is `data.database`. */
  async createPgsqlDatabase(username: string, name: string): Promise<ApiResponse<PgsqlDatabase>> {
    const response = await this.api.post(`projects/${username}/pgsql/databases`, {
      data: { name },
    });
    await this.assertStatus(response, 201);
    return response.json();
  }

  async getPgsqlDatabase(username: string, database: string): Promise<ApiResponse<PgsqlDatabase>> {
    const response = await this.api.get(
      `projects/${username}/pgsql/databases/${encodeURIComponent(database)}`
    );
    await this.assertStatus(response, 200);
    return response.json();
  }

  async deletePgsqlDatabase(username: string, database: string): Promise<void> {
    const response = await this.api.delete(
      `projects/${username}/pgsql/databases/${encodeURIComponent(database)}`
    );
    await this.assertStatus(response, 200);
  }

  /**
   * PUT .../rename answers 202 with the task that renames the database. Polls it
   * until it is terminal and throws unless it completed.
   */
  async renamePgsqlDatabase(
    username: string,
    database: string,
    newName: string
  ): Promise<TaskSnapshot> {
    const response = await this.api.put(
      `projects/${username}/pgsql/databases/${encodeURIComponent(database)}/rename`,
      { data: { name: newName } }
    );
    await this.assertStatus(response, 202);
    const taskId = taskIdFromBody(await response.json());
    if (taskId === undefined) {
      throw new Error('PUT pgsql database rename returned 202 without a task id');
    }
    const task = await waitForTask(
      { getTaskRaw: async (id) => this.rawCall(await this.api.get(`tasks/${id}`)) },
      taskId,
      { timeout: Timeouts.deploy }
    );
    if (task.status !== 'completed') {
      throw new Error(
        `pgsql database rename task ${taskId} ended ${task.status}: ${JSON.stringify(task.details)}`
      );
    }
    return task;
  }

  async listPgsqlUsers(username: string): Promise<ApiListResponse<PgsqlUser>> {
    const response = await this.api.get(`projects/${username}/pgsql/users`);
    await this.assertStatus(response, 200);
    return response.json();
  }

  /** The engine adds the `<username>_` prefix; the created name is `data.user`. */
  async createPgsqlUser(
    username: string,
    name: string,
    password: string
  ): Promise<ApiResponse<PgsqlUser>> {
    const response = await this.api.post(`projects/${username}/pgsql/users`, {
      data: { name, password },
    });
    await this.assertStatus(response, 201);
    return response.json();
  }

  async getPgsqlUser(username: string, pgsqlUser: string): Promise<ApiResponse<PgsqlUser>> {
    const response = await this.api.get(
      `projects/${username}/pgsql/users/${encodeURIComponent(pgsqlUser)}`
    );
    await this.assertStatus(response, 200);
    return response.json();
  }

  async deletePgsqlUser(username: string, pgsqlUser: string): Promise<void> {
    const response = await this.api.delete(
      `projects/${username}/pgsql/users/${encodeURIComponent(pgsqlUser)}`
    );
    await this.assertStatus(response, 200);
  }

  async renamePgsqlUser(
    username: string,
    pgsqlUser: string,
    newName: string
  ): Promise<ApiResponse<PgsqlUser>> {
    const response = await this.api.put(
      `projects/${username}/pgsql/users/${encodeURIComponent(pgsqlUser)}/rename`,
      { data: { name: newName } }
    );
    await this.assertStatus(response, 200);
    return response.json();
  }

  async changePgsqlUserPassword(
    username: string,
    pgsqlUser: string,
    password: string
  ): Promise<ApiResponse<PgsqlUser>> {
    const response = await this.api.put(
      `projects/${username}/pgsql/users/${encodeURIComponent(pgsqlUser)}/change-password`,
      { data: { password } }
    );
    await this.assertStatus(response, 200);
    return response.json();
  }

  /** `ALL PRIVILEGES`, a `, `-joined list such as `SELECT, INSERT`, or `` when none are held. */
  async getPgsqlPrivileges(
    username: string,
    pgsqlUser: string,
    database: string
  ): Promise<ApiResponse<string>> {
    const response = await this.api.get(this.privilegesPath(username, pgsqlUser, database));
    await this.assertStatus(response, 200);
    return response.json();
  }

  /** Replaces what the user holds on the database with `privileges`, joined with commas. */
  async updatePgsqlPrivileges(
    username: string,
    pgsqlUser: string,
    database: string,
    privileges: readonly string[]
  ): Promise<void> {
    const response = await this.api.put(this.privilegesPath(username, pgsqlUser, database), {
      data: { privileges: privileges.join(',') },
    });
    await this.assertStatus(response, 200);
  }

  async deletePgsqlPrivileges(
    username: string,
    pgsqlUser: string,
    database: string
  ): Promise<void> {
    const response = await this.api.delete(this.privilegesPath(username, pgsqlUser, database));
    await this.assertStatus(response, 200);
  }

  async getPgsqlServerInfo(username: string): Promise<ApiResponse<PgsqlServerInfo>> {
    const response = await this.api.get(`projects/${username}/pgsql/server-info`);
    await this.assertStatus(response, 200);
    return response.json();
  }

  private privilegesPath(username: string, pgsqlUser: string, database: string): string {
    return `projects/${username}/pgsql/privileges/${encodeURIComponent(pgsqlUser)}/${encodeURIComponent(database)}`;
  }
}

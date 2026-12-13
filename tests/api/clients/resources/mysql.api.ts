/* eslint-disable @typescript-eslint/no-explicit-any */

import { type APIResponse } from '@playwright/test';
import {
  type ApiListResponse,
  type ApiResponse,
  type MySqlDatabase,
  type MySqlUser,
  type TaskSnapshot,
} from '@/types';
import { Timeouts } from '@/config/timeouts';
import { taskIdFromBody, waitForTask } from '@/helpers/task-helpers';
import { PhpApi } from './php.api';

export class MySqlApi extends PhpApi {
  async listMySqlDatabases(username: string): Promise<ApiListResponse<MySqlDatabase>> {
    const response = await this.api.get(`projects/${username}/mysql/databases`);
    await this.assertStatus(response, 200);
    return response.json();
  }

  async createMySqlDatabase(username: string, name: string): Promise<ApiResponse<MySqlDatabase>> {
    const response = await this.api.post(`projects/${username}/mysql/databases`, {
      data: { name },
    });
    await this.assertStatus(response, [200, 201]);
    return response.json();
  }

  async deleteMySqlDatabase(username: string, name: string): Promise<void> {
    const response = await this.api.delete(`projects/${username}/mysql/databases/${name}`);
    await this.assertStatus(response, [200, 204]);
  }

  /**
   * PUT .../rename answers 202 with the task that moves the data, the grants and
   * the row. Polls it until it is terminal and throws unless it completed.
   */
  async renameMySqlDatabase(
    username: string,
    database: string,
    newName: string
  ): Promise<TaskSnapshot> {
    const response = await this.api.put(
      `projects/${username}/mysql/databases/${encodeURIComponent(database)}/rename`,
      { data: { name: newName } }
    );
    return this.completedTask(response, 'mysql database rename');
  }

  /**
   * POST .../import answers 202 with the task that loads the dump. Polls it
   * until it is terminal and throws unless it completed.
   */
  async importMySqlDatabase(
    username: string,
    database: string,
    file: string
  ): Promise<TaskSnapshot> {
    const response = await this.api.post(
      `projects/${username}/mysql/databases/${encodeURIComponent(database)}/import`,
      { data: { file } }
    );
    return this.completedTask(response, 'mysql database import');
  }

  private async completedTask(response: APIResponse, operation: string): Promise<TaskSnapshot> {
    await this.assertStatus(response, 202);
    const body: unknown = await response.json();
    const taskId = taskIdFromBody(body);
    if (taskId === undefined) {
      throw new Error(`${operation} returned 202 without a task id`);
    }
    const task = await waitForTask(
      { getTaskRaw: async (id) => this.rawCall(await this.api.get(`tasks/${id}`)) },
      taskId,
      { timeout: Timeouts.deploy }
    );
    if (task.status !== 'completed') {
      throw new Error(
        `${operation} task ${taskId} ended ${task.status}: ${JSON.stringify(task.details)}`
      );
    }
    return task;
  }

  /**
   * POST .../export answers 202 with the task that writes the dump. Polls it
   * until it is terminal and throws unless it completed.
   */
  async exportMySqlDatabase(
    username: string,
    database: string,
    options: { table?: string } = {}
  ): Promise<TaskSnapshot> {
    const response = await this.api.post(
      `projects/${username}/mysql/databases/${encodeURIComponent(database)}/export`,
      options.table === undefined ? undefined : { data: { table: options.table } }
    );
    await this.assertStatus(response, 202);
    const body: unknown = await response.json();
    const taskId = taskIdFromBody(body);
    if (taskId === undefined) {
      throw new Error('POST mysql database export returned 202 without a task id');
    }
    const task = await waitForTask(
      { getTaskRaw: async (id) => this.rawCall(await this.api.get(`tasks/${id}`)) },
      taskId,
      { timeout: Timeouts.deploy }
    );
    if (task.status !== 'completed') {
      throw new Error(
        `mysql database export task ${taskId} ended ${task.status}: ${JSON.stringify(task.details)}`
      );
    }
    return task;
  }

  async listMySqlUsers(username: string): Promise<ApiListResponse<MySqlUser>> {
    const response = await this.api.get(`projects/${username}/mysql/users`);
    await this.assertStatus(response, 200);
    return response.json();
  }

  async createMySqlUser(
    username: string,
    name: string,
    password: string
  ): Promise<ApiResponse<MySqlUser>> {
    const response = await this.api.post(`projects/${username}/mysql/users`, {
      data: { name, password },
    });
    await this.assertStatus(response, [200, 201]);
    return response.json();
  }

  /** POST /projects/{username}/mysql/users without a status expectation. */
  async createMySqlUserRaw(
    username: string,
    data: { name: string; password: string }
  ): Promise<{ status: number; body: unknown }> {
    return this.rawCall(await this.api.post(`projects/${username}/mysql/users`, { data }));
  }

  async deleteMySqlUser(username: string, name: string): Promise<void> {
    const response = await this.api.delete(`projects/${username}/mysql/users/${name}`);
    await this.assertStatus(response, [200, 204, 404]);
  }

  async getMySqlServerInfo(username: string): Promise<ApiResponse<any>> {
    const response = await this.api.get(`projects/${username}/mysql/server-info`);
    await this.assertOk(response);
    return response.json();
  }

  async getMySqlDatabase(username: string, database: string): Promise<ApiResponse<MySqlDatabase>> {
    const response = await this.api.get(`projects/${username}/mysql/databases/${database}`);
    await this.assertOk(response);
    return response.json();
  }

  async getMySqlUser(username: string, mysqlUser: string): Promise<ApiResponse<MySqlUser>> {
    const response = await this.api.get(`projects/${username}/mysql/users/${mysqlUser}`);
    await this.assertOk(response);
    return response.json();
  }

  async renameMySqlUser(
    username: string,
    oldName: string,
    newName: string
  ): Promise<ApiResponse<MySqlUser>> {
    const response = await this.api.put(`projects/${username}/mysql/users/${oldName}/rename`, {
      data: { name: newName },
    });
    await this.assertOk(response);
    return response.json();
  }

  async changeMySqlUserPassword(
    username: string,
    mysqlUser: string,
    password: string
  ): Promise<void> {
    const response = await this.api.put(
      `projects/${username}/mysql/users/${mysqlUser}/change-password`,
      {
        data: { password },
      }
    );
    await this.assertOk(response);
  }

  async getMySqlPrivileges(
    username: string,
    mysqlUser: string,
    database: string
  ): Promise<ApiResponse<any>> {
    const response = await this.api.get(
      `projects/${username}/mysql/privileges/${mysqlUser}/${database}`
    );
    await this.assertStatus(response, [200, 404]);
    if (response.status() === 200) {
      return response.json();
    }
    return { data: undefined } as ApiResponse<any>;
  }

  /**
   * Updates MySQL privileges
   * @param privileges - Array of privileges to grant (will be joined with commas)
   */
  async updateMySqlPrivileges(
    username: string,
    mysqlUser: string,
    database: string,
    privileges: string[]
  ): Promise<void> {
    const privilegesString = privileges.join(',');
    const response = await this.api.put(
      `projects/${username}/mysql/privileges/${mysqlUser}/${database}`,
      {
        data: { privileges: privilegesString },
      }
    );
    await this.assertStatus(response, [200, 204, 404]);
  }

  async deleteMySqlPrivileges(
    username: string,
    mysqlUser: string,
    database: string
  ): Promise<void> {
    const response = await this.api.delete(
      `projects/${username}/mysql/privileges/${mysqlUser}/${database}`
    );
    await this.assertStatus(response, [200, 204, 404]);
  }

  async createPhpMyAdminSsoToken(username: string): Promise<ApiResponse<{ url: string }>> {
    const response = await this.api.post(`projects/${username}/mysql/phpmyadmin-sso-token`);
    await this.assertOk(response);
    return response.json();
  }

  async usePhpMyAdminSsoToken(
    token: string
  ): Promise<ApiResponse<{ username: string; password: string }>> {
    const response = await this.api.put('mysql/phpmyadmin-sso-token', {
      data: { token },
    });
    await this.assertOk(response);
    return response.json();
  }

  /**
   * Grants database privileges (legacy)
   */
  async grantPrivileges(
    username: string,
    mysqlUser: string,
    database: string,
    privileges: string
  ): Promise<void> {
    const response = await this.api.put(
      `projects/${username}/mysql/privileges/${mysqlUser}/${database}`,
      {
        data: { privileges },
      }
    );
    await this.assertOk(response);
  }
}

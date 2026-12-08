/* eslint-disable @typescript-eslint/no-explicit-any */

import { type APIResponse } from '@playwright/test';
import {
  type ApiListResponse,
  type ApiResponse,
  type BackupContainer,
  type BackupRecord,
  type BackupSchedule,
  type CreateBackupContainerRequest,
  type CreateProjectBackupRequest,
  type RestoreBackupRequest,
  type SetBackupScheduleRequest,
  type UpdateBackupContainerRequest,
} from '@/types';
import { EngineApiBase } from '../engine-api-base';

export class BackupsApi extends EngineApiBase {
  async listBackupContainers(): Promise<ApiListResponse<BackupContainer>> {
    const response = await this.api.get('backup-containers');
    await this.assertStatus(response, 200);
    return response.json();
  }

  async getBackupContainer(id: number): Promise<ApiResponse<BackupContainer>> {
    const response = await this.api.get(`backup-containers/${id}`);
    await this.assertStatus(response, 200);
    return response.json();
  }

  async getBackupContainerRaw(id: number): Promise<{ status: number; body: any }> {
    const response = await this.api.get(`backup-containers/${id}`);
    return this.rawCall(response);
  }

  async createBackupContainer(
    data: CreateBackupContainerRequest
  ): Promise<ApiResponse<BackupContainer>> {
    const response = await this.api.post('backup-containers', { data });
    await this.assertStatus(response, [200, 201]);
    return response.json();
  }

  async createBackupContainerRaw(
    data: Partial<CreateBackupContainerRequest>
  ): Promise<{ status: number; body: any }> {
    const response = await this.api.post('backup-containers', { data });
    return this.rawCall(response);
  }

  async updateBackupContainer(
    id: number,
    data: UpdateBackupContainerRequest
  ): Promise<ApiResponse<BackupContainer>> {
    const response = await this.api.put(`backup-containers/${id}`, { data });
    await this.assertStatus(response, 200);
    return response.json();
  }

  async updateBackupContainerRaw(
    id: number,
    data: UpdateBackupContainerRequest
  ): Promise<{ status: number; body: any }> {
    const response = await this.api.put(`backup-containers/${id}`, { data });
    return this.rawCall(response);
  }

  async deleteBackupContainer(
    id: number,
    options: { deleteBackups?: boolean } = {}
  ): Promise<{ status: number; body: any }> {
    const suffix = options.deleteBackups === true ? '?delete_backups=1' : '';
    const response = await this.api.delete(`backup-containers/${id}${suffix}`);
    return this.rawCall(response);
  }

  async deleteBackupContainerSafe(id: number): Promise<number> {
    const withBackups = await this.deleteBackupContainer(id, { deleteBackups: true });
    if ([200, 202, 404].includes(withBackups.status)) {
      return withBackups.status;
    }
    return (await this.deleteBackupContainer(id)).status;
  }

  async testBackupContainer(id: number): Promise<ApiResponse<{ ok: boolean }>> {
    const response = await this.api.post(`backup-containers/${id}/test`);
    await this.assertStatus(response, 200);
    return response.json();
  }

  async testBackupContainerRaw(id: number): Promise<{ status: number; body: any }> {
    const response = await this.api.post(`backup-containers/${id}/test`);
    return this.rawCall(response);
  }

  async listProjectBackups(
    username: string,
    kind?: 'manual' | 'scheduled'
  ): Promise<ApiListResponse<BackupRecord>> {
    const response = await this.api.get(
      `projects/${username}/backups${kind ? `?kind=${kind}` : ''}`
    );
    await this.assertStatus(response, 200);
    return response.json();
  }

  async listProjectBackupsRaw(
    username: string,
    kind?: 'manual' | 'scheduled'
  ): Promise<{ status: number; body: any }> {
    const response = await this.api.get(
      `projects/${username}/backups${kind ? `?kind=${kind}` : ''}`
    );
    return this.rawCall(response);
  }

  async getProjectBackup(username: string, id: number): Promise<ApiResponse<BackupRecord>> {
    const response = await this.api.get(`projects/${username}/backups/${id}`);
    await this.assertStatus(response, 200);
    return response.json();
  }

  async getProjectBackupRaw(username: string, id: number): Promise<{ status: number; body: any }> {
    const response = await this.api.get(`projects/${username}/backups/${id}`);
    return this.rawCall(response);
  }

  async createProjectBackup(
    username: string,
    data: CreateProjectBackupRequest
  ): Promise<ApiResponse<BackupRecord>> {
    const response = await this.api.post(`projects/${username}/backups`, { data });
    await this.assertStatus(response, 202);
    return response.json();
  }

  async createProjectBackupRaw(
    username: string,
    data: Partial<CreateProjectBackupRequest>
  ): Promise<{ status: number; body: any }> {
    const response = await this.api.post(`projects/${username}/backups`, { data });
    return this.rawCall(response);
  }

  async restoreProjectBackup(
    username: string,
    id: number,
    data: RestoreBackupRequest
  ): Promise<ApiResponse<BackupRecord>> {
    const response = await this.api.post(`projects/${username}/backups/${id}/restore`, { data });
    await this.assertStatus(response, 202);
    return response.json();
  }

  async restoreProjectBackupRaw(
    username: string,
    id: number,
    data: Partial<RestoreBackupRequest>
  ): Promise<{ status: number; body: any }> {
    const response = await this.api.post(`projects/${username}/backups/${id}/restore`, { data });
    return this.rawCall(response);
  }

  async deleteProjectBackup(username: string, id: number): Promise<ApiResponse<BackupRecord>> {
    const response = await this.api.delete(`projects/${username}/backups/${id}`);
    await this.assertStatus(response, 202);
    return response.json();
  }

  async deleteProjectBackupRaw(
    username: string,
    id: number
  ): Promise<{ status: number; body: any }> {
    const response = await this.api.delete(`projects/${username}/backups/${id}`);
    return this.rawCall(response);
  }

  /** The item download is a streamed binary, so the raw Playwright response is returned. */
  async downloadProjectBackupItemRaw(
    username: string,
    backupId: number,
    itemId: number
  ): Promise<APIResponse> {
    return this.api.get(`projects/${username}/backups/${backupId}/items/${itemId}/download`);
  }

  async restoreProjectBackupIntoRaw(
    username: string,
    id: number,
    data: Record<string, unknown>
  ): Promise<{ status: number; body: any }> {
    const response = await this.api.post(`projects/${username}/backups/${id}/restore-into`, {
      data,
    });
    return this.rawCall(response);
  }

  async listKeptBackupsRaw(projectUsername?: string): Promise<{ status: number; body: any }> {
    const query = projectUsername === undefined ? '' : `?project_username=${projectUsername}`;
    const response = await this.api.get(`backups/kept${query}`);
    return this.rawCall(response);
  }

  async getKeptBackupRaw(id: number): Promise<{ status: number; body: any }> {
    const response = await this.api.get(`backups/kept/${id}`);
    return this.rawCall(response);
  }

  async deleteKeptBackupRaw(id: number): Promise<{ status: number; body: any }> {
    const response = await this.api.delete(`backups/kept/${id}`);
    return this.rawCall(response);
  }

  async restoreKeptBackupIntoRaw(
    id: number,
    data: Record<string, unknown>
  ): Promise<{ status: number; body: any }> {
    const response = await this.api.post(`backups/kept/${id}/restore-into`, { data });
    return this.rawCall(response);
  }

  async createTemplateRaw(
    username: string,
    data: { container: string; name: string }
  ): Promise<{ status: number; body: any }> {
    const response = await this.api.post(`projects/${username}/templates`, { data });
    return this.rawCall(response);
  }

  async listTemplatesRaw(container: number | string): Promise<{ status: number; body: any }> {
    const response = await this.api.get(`backup-containers/${container}/templates`);
    return this.rawCall(response);
  }

  async getTemplateRaw(
    container: number | string,
    name: string
  ): Promise<{ status: number; body: any }> {
    const response = await this.api.get(`backup-containers/${container}/templates/${name}`);
    return this.rawCall(response);
  }

  async deleteTemplateRaw(
    container: number | string,
    name: string
  ): Promise<{ status: number; body: any }> {
    const response = await this.api.delete(`backup-containers/${container}/templates/${name}`);
    return this.rawCall(response);
  }

  async getBackupKeyRaw(): Promise<{ status: number; body: any }> {
    return this.rawCall(await this.api.get('system/backup-key'));
  }

  async setBackupKeyRaw(body: Record<string, unknown>): Promise<{ status: number; body: any }> {
    return this.rawCall(await this.api.put('system/backup-key', { data: body }));
  }

  async deleteBackupKeyRaw(fingerprint: string): Promise<{ status: number; body: any }> {
    return this.rawCall(await this.api.delete(`system/backup-key/${fingerprint}`));
  }

  async listStoredBackupsRaw(
    container: number | string,
    project?: string
  ): Promise<{ status: number; body: any }> {
    const query = project === undefined ? '' : `?project=${encodeURIComponent(project)}`;
    const response = await this.api.get(`backup-containers/${container}/stored-backups${query}`);
    return this.rawCall(response);
  }

  async getStoredBackupRaw(
    container: number | string,
    project: string,
    backup: number | string
  ): Promise<{ status: number; body: any }> {
    const response = await this.api.get(
      `backup-containers/${container}/stored-backups/${project}/${backup}`
    );
    return this.rawCall(response);
  }

  async getBackupSchedule(username: string): Promise<ApiResponse<BackupSchedule | null>> {
    const response = await this.api.get(`projects/${username}/backup-schedule`);
    await this.assertStatus(response, 200);
    return response.json();
  }

  async getBackupScheduleRaw(username: string): Promise<{ status: number; body: any }> {
    const response = await this.api.get(`projects/${username}/backup-schedule`);
    return this.rawCall(response);
  }

  async setBackupSchedule(
    username: string,
    data: SetBackupScheduleRequest
  ): Promise<ApiResponse<BackupSchedule>> {
    const response = await this.api.put(`projects/${username}/backup-schedule`, { data });
    await this.assertStatus(response, 200);
    return response.json();
  }

  async setBackupScheduleRaw(
    username: string,
    data: Partial<SetBackupScheduleRequest>
  ): Promise<{ status: number; body: any }> {
    const response = await this.api.put(`projects/${username}/backup-schedule`, { data });
    return this.rawCall(response);
  }

  async deleteBackupSchedule(username: string): Promise<{ status: number; body: any }> {
    const response = await this.api.delete(`projects/${username}/backup-schedule`);
    return this.rawCall(response);
  }
}

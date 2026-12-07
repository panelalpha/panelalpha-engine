import { type ApiListResponse, type ApiResponse, type PhpErrorLog, type PhpVersion } from '@/types';
import { DomainsApi } from './domains.api';

export class PhpApi extends DomainsApi {
  async getAvailablePhpVersions(): Promise<ApiListResponse<PhpVersion>> {
    const response = await this.api.get('php/available-versions');
    await this.assertStatus(response, 200);
    return response.json();
  }

  async getDomainPhpVersion(domain: string): Promise<ApiResponse<PhpVersion>> {
    const response = await this.api.get(`domains/${domain}/php-version`);
    await this.assertStatus(response, 200);
    return response.json();
  }

  async setDomainPhpVersion(domain: string, version: PhpVersion): Promise<void> {
    const response = await this.api.put(`domains/${domain}/php-version`, {
      data: { version },
    });
    await this.assertStatus(response, [200, 204]);
  }

  async getCustomIniSettings(
    username: string,
    version: PhpVersion
  ): Promise<ApiResponse<Record<string, string>>> {
    const response = await this.api.get(
      `projects/${username}/php/custom-ini-settings?php_version=${version}`
    );
    await this.assertOk(response);
    return response.json();
  }

  /** Changes the named directives and keeps the others; `replace` makes `settings` the whole set. */
  async setCustomIniSettings(
    username: string,
    version: PhpVersion,
    settings: Record<string, string>,
    { replace = false }: { replace?: boolean } = {}
  ): Promise<void> {
    const response = await this.api.put(`projects/${username}/php/custom-ini-settings`, {
      data: { php_version: version, settings, ...(replace ? { replace: true } : {}) },
    });
    await this.assertStatus(response, 204);
  }

  async getPhpErrorLog(
    username: string,
    params: { lines?: number; since?: string; domain?: string } = {}
  ): Promise<ApiResponse<PhpErrorLog>> {
    const query = new URLSearchParams();
    if (params.lines !== undefined) {
      query.set('lines', String(params.lines));
    }
    if (params.since !== undefined) {
      query.set('since', params.since);
    }
    if (params.domain !== undefined) {
      query.set('domain', params.domain);
    }
    const suffix = query.size > 0 ? `?${query.toString()}` : '';
    const response = await this.api.get(`projects/${username}/php/error-log${suffix}`);
    await this.assertStatus(response, 200);
    return response.json();
  }

  async getDomainPhpDirectives(domain: string): Promise<ApiResponse<Record<string, string>>> {
    const response = await this.api.get(`domains/${encodeURIComponent(domain)}/php-directives`);
    await this.assertStatus(response, 200);
    return response.json();
  }

  async getDomainPhpDirectivesRaw(domain: string): Promise<{ status: number; body: unknown }> {
    const response = await this.api.get(`domains/${encodeURIComponent(domain)}/php-directives`);
    return this.rawCall(response);
  }

  async setDomainPhpDirectives(domain: string, settings: Record<string, string>): Promise<void> {
    const response = await this.api.put(`domains/${encodeURIComponent(domain)}/php-directives`, {
      data: { settings },
    });
    await this.assertStatus(response, 204);
  }

  async setDomainPhpDirectivesRaw(
    domain: string,
    settings: Record<string, string> | Record<string, unknown>
  ): Promise<{ status: number; body: unknown }> {
    const response = await this.api.put(`domains/${encodeURIComponent(domain)}/php-directives`, {
      data: { settings },
    });
    return this.rawCall(response);
  }
}

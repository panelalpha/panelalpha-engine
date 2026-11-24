import { execFileSync } from 'node:child_process';
import { mkdtempSync, readFileSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { TEST_SSL_CERT_CN } from '@/test-data/static/test-ssl-cert';

export interface TestSslCertificate {
  cert: string;
  key: string;
}

/**
 * A self-signed certificate whose names cover `domain`, since the engine refuses one that does not.
 * Its common name stays {@link TEST_SSL_CERT_CN}, so the assertions on the fixed certificate still hold.
 */
export function testSslCertificateFor(domain: string): TestSslCertificate {
  const dir = mkdtempSync(join(tmpdir(), 'pa-test-cert-'));
  try {
    execFileSync(
      'openssl',
      [
        'req',
        '-x509',
        '-newkey',
        'rsa:2048',
        '-nodes',
        '-days',
        '30',
        '-keyout',
        join(dir, 'key.pem'),
        '-out',
        join(dir, 'cert.pem'),
        '-subj',
        `/O=PanelAlpha/CN=${TEST_SSL_CERT_CN}`,
        '-addext',
        `subjectAltName=DNS:${domain}`,
      ],
      { stdio: 'pipe' }
    );

    return {
      cert: readFileSync(join(dir, 'cert.pem'), 'utf8'),
      key: readFileSync(join(dir, 'key.pem'), 'utf8'),
    };
  } finally {
    rmSync(dir, { recursive: true, force: true });
  }
}

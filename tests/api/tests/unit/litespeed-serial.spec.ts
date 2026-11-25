import { expect, test } from '@/fixtures/test-options';
import { litespeedSerial } from '@/helpers/webserver-helpers';

const ENGINE_SERIAL = 'ENGINE-SERIAL-1';

const litespeed = {
  name: 'LiteSpeed',
  slug: 'litespeed',
  metadata: { serial_number: ENGINE_SERIAL, web_panel_port: '7080' },
};

test.describe('litespeedSerial', () => {
  test('falls back to the serial /system/info reports under webserver.metadata', () => {
    expect(litespeedSerial(litespeed, {})).toBe(ENGINE_SERIAL);
  });

  test("prefers the operator's own serial", () => {
    expect(litespeedSerial(litespeed, { LITESPEED_SERIAL_NUMBER: 'MINE' })).toBe('MINE');
    expect(litespeedSerial(litespeed, { LITESPEED_SERIAL: 'OLD-NAME' })).toBe('OLD-NAME');
  });

  test('is undefined when neither the operator nor the engine has one', () => {
    expect(litespeedSerial({ slug: 'litespeed', metadata: { serial_number: '' } }, {})).toBe(
      undefined
    );
    expect(litespeedSerial('nginx', {})).toBe(undefined);
    expect(litespeedSerial(undefined, {})).toBe(undefined);
  });
});

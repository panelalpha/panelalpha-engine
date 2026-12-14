import { expect, test } from '@/fixtures/test-options';
import { isPhpMyAdminLoggedIn, isPhpMyAdminLoginForm } from '@/helpers/mysql-sso-helpers';

/** What phpmyadmin-users/signon.php answers when it hands out no session. */
function signedOutPage(message: string): string {
  return `<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><title>phpMyAdmin</title></head><body><p>${message}</p></body></html>`;
}

const sessionPage =
  '<!doctype html><html><head><title>db / sites-db | phpMyAdmin 5.2.3</title></head><body>' +
  '<div id="pma_navigation"><div id="pma_navigation_tree"></div></div>' +
  '<a href="index.php?route=/logout" class="logout">Log out</a></body></html>';

const loginForm =
  '<html><head><title>phpMyAdmin</title></head><body><form>' +
  '<input type="text" name="pma_username"><input type="password" name="pma_password">' +
  '</form></body></html>';

test.describe('phpMyAdmin SSO page helpers', () => {
  test('a spent or tampered login URL is not a session', () => {
    const page = signedOutPage(
      'This phpMyAdmin link has expired or was already used. Open phpMyAdmin again from your control panel.'
    );
    expect(isPhpMyAdminLoggedIn(page)).toBe(false);
  });

  test('the signed-out page is not a session', () => {
    const page = signedOutPage(
      'You are signed out of phpMyAdmin. Open it again from your control panel.'
    );
    expect(isPhpMyAdminLoggedIn(page)).toBe(false);
  });

  test('phpMyAdmin with its navigation panel is a session', () => {
    expect(isPhpMyAdminLoggedIn(sessionPage)).toBe(true);
  });

  test('the login form is not a session', () => {
    expect(isPhpMyAdminLoginForm(loginForm)).toBe(true);
    expect(isPhpMyAdminLoggedIn(loginForm)).toBe(false);
  });
});

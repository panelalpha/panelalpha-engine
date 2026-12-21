import os
import re
import shutil
import subprocess
import tempfile
import unittest

import dockerwork
import support
from rootbroker.actions import compose, engineservices, registry
from rootbroker.actions.shell import escapeshellarg
from rootbroker.refused import Refused

ENGINE = '/opt/panelalpha/shared-hosting'
ACCOUNT = 'bob_app'


class LeadingDashTest(unittest.TestCase):
    def test_a_database_named_like_an_option_comes_after_the_end_of_options(self):
        for name, given, build in (
            ('compose.sitesDbDump', ['-patest', ''], engineservices.dump_as),
            ('compose.sitesDbDump', ['-patest', 'wp_posts'], engineservices.dump_as),
            ('compose.sitesDbDropTable', ['-patest', 't', 'bob_app'], engineservices.sites_db_drop_table),
            ('compose.sitesDbRestoreCopy', ['alice_wp', '-patest', 'bob_app'], engineservices.sites_db_restore_copy),
        ):
            with self.subTest(action=name, given=given):
                script = build(*registry()[name].check([ENGINE, *given])[1:])
                self.assertNotIn(" '-patest' -", script)
                self.assertIn("\nD='-patest'\n", script)
                # the name reaches the client only after the end of options; a table or a filter of its output may follow
                self.assertEqual(1, script.count('"$D"'))
                self.assertRegex(script, r' -- "\$D"(?: \'wp_posts\')?(?: \| [a-z]+)?\Z')

    def test_a_copy_dumps_its_source_as_a_dump_reads_it(self):
        script = engineservices.sites_db_copy(
            *registry()['compose.sitesDbCopy'].check([ENGINE, '-patest', '-pbtest', '', 'bob_app'])[1:])
        self.assertIn("\nD='-pbtest'\n", script)
        self.assertIn('bash -c ' + escapeshellarg(engineservices.dump_as('-patest', '')) + ' | ', script)
        self.assertIn(' -- "$A" \'-patest\' \'-pbtest\'', script)


class PgsqlTest(unittest.TestCase):
    def setUp(self):
        self.scratch = dockerwork.Scratch()
        self.engine = self.scratch.inside(ENGINE)

    def tearDown(self):
        self.scratch.close()

    def test_a_database_named_like_an_option_is_only_ever_the_value_of_dbname(self):
        for name, given, build in (
            ('compose.sitesPgsqlDump', ['-patest'], engineservices.sites_pgsql_dump),
            ('compose.sitesPgsqlRestore', ['-patest'], engineservices.sites_pgsql_restore),
            ('compose.sitesPgsqlCopy', ['-patest', '-pbtest'], engineservices.sites_pgsql_copy),
        ):
            with self.subTest(action=name):
                script = build(*registry()[name].check([ENGINE, *given])[1:])
                self.assertNotIn(" '-patest'", script)
                self.assertIn("--dbname='-patest'", script)

    def test_the_restore_runs_as_the_databases_own_role(self):
        self.assertTrue(engineservices.sites_pgsql_restore('bob_app').endswith(
            "--dbname='bob_app' -c 'SET ROLE \"bob_app:owner\"' -f -"))

    def test_the_dump_runs_as_the_databases_own_load_role_set_to_its_owner_and_never_as_the_superuser(self):
        self.assertEqual(engineservices.sites_pgsql_dump('alice_app'),
                         "pg_dump --username='alice_app:load' --role='alice_app:owner' --no-owner --no-privileges "
                         "--dbname='alice_app'")
        for script in (engineservices.sites_pgsql_dump('alice_app'), engineservices.sites_pgsql_copy('alice_app', 'bob_app')):
            with self.subTest(script=script):
                self.assertNotIn('postgres', script)
        self.assertTrue(engineservices.sites_pgsql_copy('alice_app', 'bob_app').startswith(
            "pg_dump --username='alice_app:load' --role='alice_app:owner' "))

    def test_a_name_that_could_leave_its_quotes_is_refused(self):
        for name in ("a'b", 'a"b', 'a b', 'a;id', '', 'a$b', 'a\nb', 'é'):
            for action, given in (
                ('compose.sitesPgsqlDump', [name]),
                ('compose.sitesPgsqlRestore', [name]),
                ('compose.sitesPgsqlCopy', [name, 'bob_app']),
                ('compose.sitesPgsqlCopy', ['alice_app', name]),
            ):
                with self.subTest(action=action, name=name), self.assertRaises(Refused):
                    found = registry()[action]
                    dockerwork.close(found.plan(found.check([self.engine, *given]), self.scratch.policy, False))

    def test_only_the_engines_project_directory_is_accepted(self):
        for action, given in (('compose.sitesPgsqlRestore', ['bob_app']), ('compose.sitesPgsqlRemove', [])):
            found = registry()[action]
            for directory in (self.scratch.inside(ENGINE + '/users/alice'), '/'):
                with self.subTest(action=action, directory=directory), self.assertRaises(Refused):
                    dockerwork.close(found.plan(found.check([directory, *given]), self.scratch.policy, False))


class RefusalTest(unittest.TestCase):
    def setUp(self):
        self.scratch = dockerwork.Scratch()
        self.engine = self.scratch.inside(ENGINE)

    def tearDown(self):
        self.scratch.close()

    def refused(self, action, *given):
        found = registry()[action]
        with self.assertRaises(Refused):
            plan = found.plan(found.check([self.engine, *given]), self.scratch.policy, False)
            dockerwork.close(plan)

    def test_a_name_that_could_leave_its_quotes_is_refused(self):
        for name in ("a'b", 'a b', 'a;id', 'a`b', '', 'a$b', 'a\nb', 'é'):
            with self.subTest(name=name):
                self.refused('compose.sitesDbDump', name, '')
                self.refused('compose.sitesDbDropTable', name, 't', 'bob_app')
                self.refused('compose.sitesDbCopy', name, 'bob_wp', '', 'bob_app')
                self.refused('compose.sitesDbCopy', 'alice_wp', name, '', 'bob_app')
                self.refused('compose.sitesDbRestoreCopy', name, 'bob_wp', 'bob_app')
                self.refused('compose.sitesDbRestoreCopy', 'alice_wp', name, 'bob_app')

    def test_a_table_that_could_leave_its_quotes_or_backticks_is_refused(self):
        for name in ("t'", 't`', 't;x', 't\n', 't x', '-t'):
            with self.subTest(name=name):
                self.refused('compose.sitesDbDump', 'alice_wp', name)
                self.refused('compose.sitesDbDropTable', 'alice_wp', name, 'bob_app')
                self.refused('compose.sitesDbCopy', 'alice_wp', 'bob_wp', name, 'bob_app')
        self.refused('compose.sitesDbDropTable', 'alice_wp', '', 'bob_app')

    def test_the_import_account_is_only_a_plain_account_and_never_root(self):
        for account in ("a'b", 'b`b', 'b@%', 'root', 'ROOT', 'a b', 'pa.import.x'):
            with self.subTest(account=account):
                self.refused('compose.sitesDbCopy', 'alice_wp', 'bob_wp', '', account)
                self.refused('compose.sitesDbRestoreCopy', 'alice_wp', 'bob_wp', account)
                self.refused('compose.sitesDbDropTable', 'bob_wp', 'wp_posts', account)
        self.refused('compose.sitesDbCopy', 'alice_wp', 'bob_wp', '', 'bob_app', 'bob_shop')
        self.refused('compose.sitesDbRestoreCopy', 'alice_wp', 'bob_wp', 'bob_app', 'bob_shop')

    def test_an_empty_import_account_asks_for_a_temporary_one(self):
        found = registry()['compose.sitesDbCopy']
        self.assertEqual(list(found.check([self.engine, 'alice_wp', 'bob_wp', '', ''])[1:]), ['alice_wp', 'bob_wp', '', ''])

    def test_the_import_signs_in_as_the_account_and_only_its_sign_in_is_root_s(self):
        copy = engineservices.sites_db_copy('alice_wp', 'bob_wp', '', 'bob_app')
        restore_copy = engineservices.sites_db_restore_copy('alice_wp', 'bob_wp', 'bob_app')
        drop = engineservices.sites_db_drop_table('bob_wp', 'wp_posts', 'bob_app')
        for script in (copy, restore_copy, drop):
            self.assertTrue(script.endswith(' | env -i PATH="$PATH" MYSQL_PWD="$T" mariadb --local-infile=0 --default-character-set=utf8mb4 --sandbox --show-warnings --xml --user="$A" -- "$D" | warnings'))
            self.assertIn("A='bob_app'\nD='bob_wp'\n", script)
            self.assertNotIn('export', script)
        self.assertNotIn('MYSQL_PWD="$MYSQL_ROOT_PASSWORD" mariadb-dump', copy)
        self.assertNotIn('mariadb-dump', restore_copy)
        self.assertIn("printf '%s\\n' 'DROP TABLE IF EXISTS `wp_posts`;' | env -i ", drop)

    def test_no_client_that_reads_or_writes_a_project_s_database_signs_in_as_root(self):
        """Root's helpers make, grant and drop the account; the mariadb or mariadb-dump that reads the database or runs
        the stream is the one `env -i` starts, with that account's password and no other."""
        for body in (engineservices.dump_as('alice_wp', ''), engineservices.dump_as('alice_wp', 't'),
                     engineservices.sites_db_copy('alice_wp', 'bob_wp', '', ''),
                     engineservices.sites_db_restore_copy('alice_wp', 'bob_wp', 'bob_app'),
                     engineservices.sites_db_drop_table('bob_wp', 't', '')):
            with self.subTest(body=body[-80:]):
                self.assertFalse(body.startswith('export'))
                for line in body.split('\n'):
                    if '-uroot' in line:
                        self.assertRegex(line.strip(), r'\A(?:query|secret)\(\) \{ MYSQL_PWD="\$MYSQL_ROOT_PASSWORD" mariadb -uroot[ ;]')
                clients = re.findall(r'env -i PATH="\$PATH" MYSQL_PWD="\$T" mariadb(?:-dump)? [^|\n]*--user="\$A"', body)
                self.assertTrue(clients)
                for client in clients:
                    self.assertNotIn('root', client)

    def test_a_dump_that_names_no_character_set_is_read_as_utf8mb4(self):
        """Under `env -i` the client's default is latin1, which would store every non-ASCII character of a dump without
        SET NAMES double-encoded."""
        for script in (engineservices.sites_db_copy('alice_wp', 'bob_wp', '', 'bob_app'),
                       engineservices.sites_db_restore_copy('alice_wp', 'bob_wp', 'bob_app'),
                       engineservices.sites_db_restore_copy('bob_wp', 'bob_wp', 'bob_app')):
            with self.subTest(script=script[-60:]):
                self.assertRegex(script, r'(?m)\bmariadb [^|\n]*--local-infile=0 [^|\n]*--default-character-set=utf8mb4 ')

    def test_only_the_engines_project_directory_is_accepted(self):
        found = registry()['compose.sitesDbRestoreCopy']
        for directory in (self.scratch.inside(ENGINE + '/users/alice'), '/', self.scratch.inside('/home/alice/project')):
            with self.subTest(directory=directory), self.assertRaises(Refused):
                found.plan(found.check([directory, 'bob_wp', 'bob_wp', 'bob_app']), self.scratch.policy, False)

    def test_sites_db_has_no_root_restore_any_more(self):
        self.assertNotIn('compose.sitesDbRestore', registry())


@unittest.skipUnless(shutil.which('perl'), 'needs perl')
class RewriteTest(unittest.TestCase):
    def rewrite(self, dump, source='alice_wp', target='bob_wp', account=ACCOUNT):
        script = engineservices.schema_rewrite(source, target)
        result = subprocess.run(['sh', '-c', script], input=dump.encode(), capture_output=True, check=True,
                                env={**os.environ, 'A': account})
        return result.stdout.decode()

    def test_row_data_stays_untouched_and_the_trigger_moves_to_the_target(self):
        out = self.rewrite('\n'.join([
            'LOCK TABLES `t` WRITE;',
            'INSERT INTO `t` VALUES',
            "(1,'alice_wp.example'),",
            "(2,'`alice_wp`.x'),",
            "(3,'plain');",
            'UNLOCK TABLES;',
            '/*!50003 CREATE*/ /*!50017 DEFINER=`root`@`localhost`*/ /*!50003 TRIGGER alice_wp.trg BEFORE INSERT ON '
            'alice_wp.t FOR EACH ROW SET NEW.v = UPPER(NEW.v) */;;',
        ]))
        self.assertIn("(1,'alice_wp.example')", out)
        self.assertIn("(2,'`alice_wp`.x')", out)
        self.assertIn('/*!50017 DEFINER=`bob_app`@`%`*/', out)
        self.assertIn('TRIGGER bob_wp.trg', out)
        self.assertIn('ON bob_wp.t', out)

    def test_every_definer_goes_to_the_import_account_and_never_root(self):
        lines = self.rewrite('\n'.join([
            'CREATE DEFINER=`alice_wp`@`%` PROCEDURE `p_own`()',
            'CREATE DEFINER=`root`@`localhost` PROCEDURE `p_root`()',
            'CREATE DEFINER=`alice_gone`@`%` PROCEDURE `p_gone`()',
            'CREATE DEFINER=`alice_wp`@`localhost` PROCEDURE `p_other_host`()',
            'CREATE DEFINER=`we``ird`@`%` FUNCTION `f_odd`() RETURNS int(11)',
            'CREATE DEFINER=`some_role` PROCEDURE `p_role`()',
            '/*!50013 DEFINER=`root`@`localhost` SQL SECURITY DEFINER */',
            "/*!50003 CREATE*/ /*!50017 DEFINER=`root`@`localhost`*/ /*!50003 TRIGGER t BEFORE INSERT ON t FOR EACH ROW "
            "SET @x = 'DEFINER=`alice_wp`@`%`' */;;",
            '/*!50106 CREATE*/ /*!50117 DEFINER=`root`@`%`*/ /*!50106 EVENT `e` ON SCHEDULE EVERY 1 DAY DO DELETE FROM t */ ;;',
            'INSERT INTO `t` VALUES',
            "(1,'DEFINER=`root`@`localhost`');",
        ])).split('\n')
        for index, routine in ((0, 'PROCEDURE `p_own`()'), (1, 'PROCEDURE `p_root`()'), (2, 'PROCEDURE `p_gone`()'),
                               (3, 'PROCEDURE `p_other_host`()'), (4, 'FUNCTION `f_odd`() RETURNS int(11)'),
                               (5, 'PROCEDURE `p_role`()')):
            self.assertEqual(lines[index], 'CREATE DEFINER=`bob_app`@`%` ' + routine)
        self.assertEqual(lines[6], '/*!50013 DEFINER=`bob_app`@`%` SQL SECURITY DEFINER */')
        self.assertTrue(lines[7].startswith('/*!50003 CREATE*/ /*!50017 DEFINER=`bob_app`@`%`*/'))
        self.assertIn("SET @x = 'DEFINER=`alice_wp`@`%`'", lines[7])
        self.assertTrue(lines[8].startswith('/*!50106 CREATE*/ /*!50117 DEFINER=`bob_app`@`%`*/'))
        self.assertEqual(lines[10], "(1,'DEFINER=`root`@`localhost`');")
        for line in lines[:9]:
            self.assertNotIn('`root`', line)

    def test_a_definer_written_inside_a_string_never_moves_where_the_string_ends(self):
        def quoting(text):
            return [c for c in text if c in '\'"\\']

        own = 'CREATE DEFINER=`alice_wp`@`%` PROCEDURE `p`() '
        for body in ("SELECT 'DEFINER=`', `c`, ' ; GRANT ALL ON *.* TO evil; SELECT ';",
                     'SELECT "DEFINER=`", `c`, " ; DROP DATABASE bob_wp; SELECT ";',
                     "SELECT 'DEFINER=`\\\\', `c`, ' ; GRANT ALL ON *.* TO evil; -- ';",
                     "SELECT 'DEFINER=`x`@`'', `c`, ' ; GRANT ALL ON *.* TO evil; -- ';"):
            with self.subTest(body=body):
                out = self.rewrite(own + body)
                self.assertTrue(out.startswith('CREATE DEFINER=`bob_app`@`%` PROCEDURE `p`() '))
                self.assertEqual(quoting(out), quoting(own + body))
                self.assertTrue(out.endswith(body.split('`c`', 1)[1]))

    def test_a_database_name_reaches_the_rewrite_as_an_argument(self):
        script = engineservices.schema_rewrite('alice-wp', 'bob-wp')
        self.assertTrue(script.endswith(' -- "$A" \'alice-wp\' \'bob-wp\''))
        self.assertEqual(self.rewrite('CREATE TABLE `alice-wp`.`t` (x int);', 'alice-wp', 'bob-wp'),
                         'CREATE TABLE `bob-wp`.`t` (x int);')
        self.assertEqual(self.rewrite('SELECT 1 FROM alice_wpx.t, xalice_wp.t, `alice_wpx`.t;'),
                         'SELECT 1 FROM alice_wpx.t, xalice_wp.t, `alice_wpx`.t;')

    def test_a_definer_in_single_quotes_without_quotes_or_with_spaces_goes_to_the_import_account(self):
        """A dump written by hand or by another tool quotes the definer in any way MariaDB accepts; the parts keep
        their single or double quotes, so no string moves."""
        lines = self.rewrite('\n'.join([
            "CREATE DEFINER='root'@'localhost' VIEW v1 AS SELECT 1;",
            'CREATE DEFINER=root@localhost VIEW v2 AS SELECT 1;',
            'CREATE DEFINER = `root`@`localhost` VIEW v3 AS SELECT 1;',
            'CREATE DEFINER="root"@"localhost" PROCEDURE p() SELECT 1;',
            "CREATE DEFINER='root'@`localhost` VIEW v4 AS SELECT 1;",
            'create definer=CURRENT_USER() trigger trg before insert on t for each row set @a = 1;',
            "CREATE ALGORITHM=UNDEFINED DEFINER = 'root' @ 'localhost' SQL SECURITY DEFINER VIEW v5 AS SELECT 1;",
        ])).split('\n')
        self.assertEqual(lines, [
            "CREATE DEFINER='bob_app'@'%' VIEW v1 AS SELECT 1;",
            'CREATE DEFINER=`bob_app`@`%` VIEW v2 AS SELECT 1;',
            'CREATE DEFINER = `bob_app`@`%` VIEW v3 AS SELECT 1;',
            'CREATE DEFINER="bob_app"@"%" PROCEDURE p() SELECT 1;',
            "CREATE DEFINER='bob_app'@`%` VIEW v4 AS SELECT 1;",
            'create definer=`bob_app`@`%` trigger trg before insert on t for each row set @a = 1;',
            "CREATE ALGORITHM=UNDEFINED DEFINER = 'bob_app'@'%' SQL SECURITY DEFINER VIEW v5 AS SELECT 1;",
        ])

    def test_string_literals_of_any_statement_stay_as_written(self):
        """Only a CREATE's own DEFINER clause and the schema outside strings change: an UPDATE, a lowercase or
        INSERT IGNORE row and a view's literal kept being rewritten."""
        literal = 'DEFINER=`root`@`localhost`'
        dump = [
            f"UPDATE t SET v='{literal}';",
            f"insert into t values ('{literal}', 'alice_wp.y');",
            f"INSERT IGNORE INTO t VALUES ('{literal}', '`alice_wp`.z');",
            f"CREATE VIEW v1 AS SELECT '{literal}' AS x;",
            f"CREATE DEFINER=`root`@`localhost` VIEW v2 AS SELECT '{literal}' AS x, 'alice_wp.' AS y FROM `alice_wp`.`t`;",
            "SELECT 'it''s alice_wp.', \"alice_wp.\", alice_wp.t2 FROM `it's`;",
        ]
        self.assertEqual(self.rewrite('\n'.join(dump)).split('\n'), [
            *dump[:4],
            f"CREATE DEFINER=`bob_app`@`%` VIEW v2 AS SELECT '{literal}' AS x, 'alice_wp.' AS y FROM `bob_wp`.`t`;",
            "SELECT 'it''s alice_wp.', \"alice_wp.\", bob_wp.t2 FROM `it's`;",
        ])
        self.assertEqual(self.rewrite('\n'.join(dump), 'bob_wp', 'bob_wp').split('\n')[:4], dump[:4])


STUB_MARIADB = r'''#!/bin/bash
d="${STUB:-$(cd "$(dirname "$0")/.." && pwd)}"
case " $* " in
*" --sandbox "*)
    printf 'import pwd=%s %s\n' "$MYSQL_PWD" "$*" >> "$d/log"
    printf 'import env root=%s stub=%s\n' "${MYSQL_ROOT_PASSWORD-unset}" "${STUB-unset}" >> "$d/log"
    if flock -n "$d/lock" true; then echo 'lock free during import' >> "$d/log"; else echo 'lock held during import' >> "$d/log"; fi
    printf 'grant during import: %s\n' "$(cat "$d/grant" 2>/dev/null)" >> "$d/log"
    cat > "$d/imported"
    [ -e "$d/import-output" ] && cat "$d/import-output"
    [ -e "$d/import-changes-grant" ] && cp "$d/import-changes-grant" "$d/grant"
    [ -e "$d/import-kill" ] && kill -KILL $$
    exit "$(cat "$d/import-exit" 2>/dev/null || echo 0)" ;;
*" -e "*)
    sql="${@: -1}"
    printf 'query pwd=%s %s\n' "$MYSQL_PWD" "$sql" >> "$d/log"
    case $sql in
    SELECT*)
        n=$(( $(cat "$d/reads" 2>/dev/null || echo 0) + 1 )); echo "$n" > "$d/reads"
        method=$(sed -n "${n}p" "$d/methods"); [ -n "$method" ] || method=$(tail -n 1 "$d/methods"); echo "$method" ;;
    "SHOW GRANTS FOR "*)
        echo 'GRANT USAGE ON *.* TO `bob_app`@`%`'
        [ -s "$d/grant" ] || exit 0
        case " $* " in
        *" -r "*) cat "$d/grant" ;;
        *) sed 's/\\/\\\\/g' "$d/grant" ;;
        esac ;;
    *" TO 'pa.dump."*) ;;
    "GRANT ALL PRIVILEGES ON "*" TO '"*)
        printf '%s\n' "$sql" | sed "s/ TO '\([^']*\)'@'%'/ TO \`\1\`@\`%\`/" > "$d/grant" ;;
    GRANT*)
        printf '%s\n' "$sql" > "$d/grant" ;;
    REVOKE*)
        [ -e "$d/restore-fails" ] && exit 1
        : > "$d/grant" ;;
    ALTER*)
        [ -e "$d/restore-fails" ] && exit 1 ;;
    DROP*)
        [ -e "$d/drop-fails" ] && exit 1 ;;
    esac
    exit 0 ;;
*)
    printf 'stdin pwd=%s %s\n' "$MYSQL_PWD" "$(cat)" >> "$d/log" ;;
esac
'''
HASH = '*' + '0123456789ABCDEF' * 2 + '01234567'
NEWER = '*' + 'FEDCBA9876543210' * 2 + '76543210'
OWN_GRANT = 'GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, DROP ON `bob\\_wp`.* TO `bob_app`@`%`'
ALL_GRANT = 'GRANT ALL PRIVILEGES ON `bob\\_wp`.* TO `bob_app`@`%`'
DUMP = r'''#!/bin/bash
d="${STUB:-$(cd "$(dirname "$0")/.." && pwd)}"
printf 'dump pwd=%s %s\n' "$MYSQL_PWD" "$*" >> "$d/log"
printf 'dump env root=%s stub=%s\n' "${MYSQL_ROOT_PASSWORD-unset}" "${STUB-unset}" >> "$d/log"
echo 'CREATE DEFINER=`root`@`localhost` PROCEDURE p() SELECT 1;'
[ -e "$d/dump-kill" ] && kill -KILL $$
exit "$(cat "$d/dump-exit" 2>/dev/null || echo 0)"
'''


@unittest.skipUnless(shutil.which('flock') and shutil.which('bash'), 'needs flock and bash')
class ImportScriptTest(unittest.TestCase):
    """The import script against a stand-in mariadb: what root does, what the account does, and what the trap undoes."""

    def setUp(self):
        self.stub = tempfile.mkdtemp(prefix='broker-import-')
        os.mkdir(os.path.join(self.stub, 'bin'))
        for name, body in (('mariadb', STUB_MARIADB), ('mariadb-dump', DUMP)):
            path = os.path.join(self.stub, 'bin', name)
            with open(path, 'w') as f:
                f.write(body)
            os.chmod(path, 0o755)
        self.methods(f'mysql_native_password {HASH}')
        self.flag('grant', OWN_GRANT + '\n')

    def tearDown(self):
        shutil.rmtree(self.stub)

    def methods(self, *lines):
        with open(os.path.join(self.stub, 'methods'), 'w') as f:
            f.write('\n'.join(lines) + '\n')

    def flag(self, name, content=''):
        with open(os.path.join(self.stub, name), 'w') as f:
            f.write(content)

    def read(self, name):
        with open(os.path.join(self.stub, name)) as f:
            return f.read()

    def fresh(self):
        for name in ('log', 'reads', 'imported'):
            if os.path.exists(os.path.join(self.stub, name)):
                os.remove(os.path.join(self.stub, name))

    def run_script(self, script):
        for lock in ('bob_app', 'database-bob_wp'):
            script = script.replace(f'{engineservices.IMPORT_LOCK_DIR}/panelalpha-sites-db-import-{lock}',
                                    os.path.join(self.stub, 'lock'))
        env = {'PATH': os.path.join(self.stub, 'bin') + ':' + os.environ['PATH'], 'STUB': self.stub,
               'MYSQL_ROOT_PASSWORD': 'r00t'}
        result = subprocess.run(['bash', '-c', script], input=b'CREATE DEFINER=`alice_wp`@`%` VIEW v AS SELECT 1;\n',
                                env=env, capture_output=True, timeout=30)
        return result, self.read('log').splitlines()

    def copy(self, account='bob_app'):
        return self.run_script(engineservices.sites_db_copy('alice_wp', 'bob_wp', '', account))

    def restored(self, lines, hash_=HASH):
        return f"query pwd=r00t ALTER USER 'bob_app'@'%' IDENTIFIED VIA mysql_native_password USING '{hash_}'" in lines

    def test_root_adds_a_second_sign_in_the_account_imports_with_and_the_trap_takes_it_back(self):
        for script in (engineservices.sites_db_copy('alice_wp', 'bob_wp', '', 'bob_app'),
                       engineservices.sites_db_restore_copy('alice_wp', 'bob_wp', 'bob_app')):
            with self.subTest(script=script[-60:]):
                self.fresh()
                result, lines = self.run_script(script)
                self.assertEqual(result.returncode, 0, result.stderr)
                added = next(line for line in lines if line.startswith('stdin pwd=r00t ALTER USER'))
                temporary = added.rsplit("PASSWORD('", 1)[1].rstrip("')")
                self.assertRegex(temporary, r'\A[A-Za-z0-9]{32}\Z')
                self.assertIn(f"IDENTIFIED VIA mysql_native_password USING '{HASH}' OR mysql_native_password USING", added)
                imported = f'import pwd={temporary} --local-infile=0 --default-character-set=utf8mb4 --sandbox --show-warnings --xml --user=bob_app -- bob_wp'
                self.assertLess(lines.index(added), lines.index(imported))
                self.assertIn('lock held during import', lines)
                self.assertEqual(lines[-1], f"query pwd=r00t ALTER USER 'bob_app'@'%' IDENTIFIED VIA mysql_native_password USING '{HASH}'")
                self.assertEqual([line for line in lines if temporary in line], [added, imported])
                self.assertIn('DEFINER=`bob_app`@`%`', self.read('imported'))

    def test_the_client_loading_the_stream_reads_no_local_file_and_has_no_root_password(self):
        """A dump's `LOAD DATA LOCAL INFILE '/proc/self/environ'` stored the client's environment, sites-db's root
        password included, in a table the project reads back."""
        for script in (engineservices.sites_db_copy('alice_wp', 'bob_wp', '', 'bob_app'),
                       engineservices.sites_db_restore_copy('alice_wp', 'bob_wp', 'bob_app'),
                       engineservices.sites_db_copy('alice_wp', 'bob_wp', '', '')):
            with self.subTest(script=script[-60:]):
                self.fresh()
                result, lines = self.run_script(script)
                self.assertEqual(result.returncode, 0, result.stderr)
                imported = next(line for line in lines if line.startswith('import pwd='))
                self.assertIn(' --local-infile=0 ', imported)
                self.assertIn('import env root=unset stub=unset', lines)

    def test_only_the_first_warnings_and_their_count_leave_the_import(self):
        """A dump's SELECT prints its rows to the client's output, beside the warnings the import's task log keeps."""
        shown = [f'Warning (Code 1265): Data truncated for column \'c{i}\' at row 1' for i in range(engineservices.IMPORT_WARNINGS + 5)]
        rows = ['<?xml version="1.0"?>', '', '<resultset statement="SELECT * FROM secret" xmlns:xsi="x">', '  <row>',
                '\t<field name="secret_row">value</field>', '  </row>', '</resultset>']
        self.flag('import-output', '\n'.join([*rows, 'Note (Code 1051): Unknown table', *shown]) + '\n')
        result, _ = self.run_script(engineservices.sites_db_restore_copy('alice_wp', 'bob_wp', 'bob_app'))
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual(result.stdout.decode().splitlines(),
                         [*shown[:engineservices.IMPORT_WARNINGS], f'warnings {engineservices.IMPORT_WARNINGS + 5}'])

    def test_a_row_of_the_dump_that_reads_like_a_warning_is_not_one(self):
        """`SELECT 'Warning (Code 4242): from dump'` reported a warning MySQL never gave, twice with its column name."""
        fake = 'Warning (Code 4242): from dump'
        self.flag('import-output', '\n'.join([
            '<?xml version="1.0"?>', '', f'<resultset statement="SELECT \'{fake}\'" xmlns:xsi="x">', '  <row>',
            f'\t<field name="{fake}">{fake}</field>', '  </row>', '</resultset>',
            '<?xml version="1.0"?>', '', '<resultset statement="SELECT \'a\\n x\'" xmlns:xsi="x">', '  <row>',
            '\t<field name="x">a', f'{fake}</field>', '  </row>', '</resultset>',
            '<?xml version="1.0"?>', '', '<resultset statement="SELECT 1 WHERE 0" xmlns:xsi="x"></resultset>',
            "Warning (Code 1264): Out of range value for column 'c' at row 1",
        ]) + '\n')
        result, lines = self.run_script(engineservices.sites_db_restore_copy('bob_wp', 'bob_wp', 'bob_app'))
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual(result.stdout.decode().splitlines(),
                         ["Warning (Code 1264): Out of range value for column 'c' at row 1", 'warnings 1'])
        self.assertIn(' --xml ', next(line for line in lines if line.startswith('import pwd=')))

    def test_the_account_has_every_privilege_on_the_target_while_importing_and_its_own_grant_back_after(self):
        result, lines = self.copy()
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertIn(f'grant during import: {ALL_GRANT}', lines)
        self.assertEqual(self.read('grant'), OWN_GRANT + '\n')
        self.assertIn("query pwd=r00t GRANT ALL PRIVILEGES ON `bob\\_wp`.* TO 'bob_app'@'%'", lines)
        self.assertNotIn('ON *.*', ' '.join(line for line in lines if 'GRANT ALL' in line))

    def test_the_grant_and_revoke_escape_the_wildcards_of_the_database_name(self):
        """MariaDB reads `_` and `%` in a database grant as wildcards, also inside backticks: `abc__app` covers another
        project's `abcb_app`."""
        self.assertEqual(engineservices.grant_database('abc__app'), 'abc\\_\\_app')
        self.assertEqual(engineservices.grant_database('a%b\\c`d'), 'a\\%b\\\\c``d')
        self.flag('grant')
        result, lines = self.run_script(engineservices.sites_db_copy('alice_wp', 'abc__app', '', 'bob_app'))
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertIn("query pwd=r00t GRANT ALL PRIVILEGES ON `abc\\_\\_app`.* TO 'bob_app'@'%'", lines)
        self.assertIn("query pwd=r00t REVOKE ALL PRIVILEGES ON `abc\\_\\_app`.* FROM 'bob_app'@'%'", lines)
        self.assertFalse([line for line in lines if 'abc__app`' in line])
        self.assertEqual(self.read('grant'), '')

    def test_an_account_with_no_grant_on_the_target_has_none_again_after(self):
        self.flag('grant')
        result, lines = self.copy()
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertIn(f'grant during import: {ALL_GRANT}', lines)
        self.assertEqual(self.read('grant'), '')

    def test_an_account_that_already_had_every_privilege_keeps_it_untouched(self):
        self.flag('grant', ALL_GRANT + '\n')
        result, lines = self.copy()
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertFalse([line for line in lines if 'REVOKE' in line])
        self.assertEqual(self.read('grant'), ALL_GRANT + '\n')

    def test_a_grant_changed_during_the_import_is_kept(self):
        changed = 'GRANT SELECT ON `bob\\_wp`.* TO `bob_app`@`%`'
        self.flag('import-changes-grant', changed + '\n')
        result, lines = self.copy()
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertFalse([line for line in lines if 'REVOKE' in line])
        self.assertEqual(self.read('grant'), changed + '\n')

    def test_a_failed_import_still_takes_the_sign_in_and_the_grant_back_and_fails_with_its_code(self):
        self.flag('import-exit', '3')
        result, lines = self.copy()
        self.assertEqual(result.returncode, 3)
        self.assertTrue(self.restored(lines))
        self.assertEqual(self.read('grant'), OWN_GRANT + '\n')

    def test_a_killed_import_still_takes_the_sign_in_and_the_grant_back(self):
        self.flag('import-kill')
        result, lines = self.copy()
        self.assertEqual(result.returncode, 137)
        self.assertTrue(self.restored(lines))
        self.assertEqual(self.read('grant'), OWN_GRANT + '\n')

    def test_the_sign_in_is_put_back_as_it_is_by_then_so_a_password_changed_meanwhile_is_kept(self):
        self.methods(f'mysql_native_password {HASH}', f'mysql_native_password {NEWER}')
        result, lines = self.copy()
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertTrue(self.restored(lines, NEWER))
        self.assertFalse(self.restored(lines, HASH))

    def test_an_account_that_is_missing_or_signs_in_otherwise_is_refused_and_nothing_is_touched(self):
        for method in ('NULL', 'ed25519 abc', f'mysql_native_password {HASH}x', "mysql_native_password ' OR 1"):
            with self.subTest(method=method):
                self.methods(method)
                self.fresh()
                result, lines = self.copy()
                self.assertEqual(result.returncode, 1)
                self.assertIn(b'refused', result.stderr)
                self.assertEqual([line for line in lines if not line.startswith('query pwd=r00t SELECT')], [])
                self.assertEqual(self.read('grant'), OWN_GRANT + '\n')

    def test_a_sign_in_that_cannot_be_taken_back_fails_the_import_and_says_so(self):
        self.flag('restore-fails')
        result, lines = self.copy()
        self.assertEqual(result.returncode, 1)
        self.assertIn(b'was not taken back', result.stderr)

    def test_with_no_account_a_temporary_one_imports_owns_every_definer_and_is_dropped(self):
        for exit_code in ('0', '3'):
            with self.subTest(exit_code=exit_code):
                self.fresh()
                self.flag('import-exit', exit_code)
                result, lines = self.copy(account='')
                self.assertEqual(result.returncode, int(exit_code), result.stderr)
                created = next(line for line in lines if line.startswith("stdin pwd=r00t CREATE USER 'pa.import."))
                name = created.split("'")[1]
                password = created.rsplit("IDENTIFIED BY '", 1)[1].rstrip("'")
                self.assertRegex(name, r'\Apa\.import\.[0-9a-f]{16}\Z')
                self.assertRegex(password, r'\A[A-Za-z0-9]{32}\Z')
                self.assertIn(f"query pwd=r00t GRANT ALL PRIVILEGES ON `bob\\_wp`.* TO '{name}'@'%'", lines)
                self.assertIn(f'import pwd={password} --local-infile=0 --default-character-set=utf8mb4 --sandbox --show-warnings --xml --user={name} -- bob_wp', lines)
                self.assertIn('lock held during import', lines)
                self.assertIn(f'DEFINER=`{name}`@`%`', self.read('imported'))
                self.assertNotIn('`root`', self.read('imported'))
                self.assertEqual(lines[-1], f"query pwd=r00t DROP USER IF EXISTS '{name}'@'%'")
                self.assertFalse([line for line in lines if 'SHOW GRANTS' in line or 'ALTER USER' in line])
                self.assertEqual(self.read('grant'), ALL_GRANT.replace('bob_app', name) + '\n')

    def test_each_import_has_its_own_temporary_account(self):
        names = set()
        for _ in range(2):
            self.fresh()
            result, lines = self.copy(account='')
            names.add(next(line for line in lines if 'CREATE USER' in line).split("'")[1])
        self.assertEqual(len(names), 2)

    def test_a_copy_dumps_its_source_as_a_temporary_account_of_its_own_and_never_as_root(self):
        result, lines = self.copy()
        self.assertEqual(result.returncode, 0, result.stderr)
        dumped = next(line for line in lines if line.startswith('dump pwd='))
        self.assertRegex(dumped, r' --user=pa\.dump\.[0-9a-f]{16} -- alice_wp\Z')
        self.assertNotIn('dump pwd=r00t', dumped)
        self.assertIn('dump env root=unset stub=unset', lines)
        name = dumped.rsplit('--user=', 1)[1].split(' ')[0]
        self.assertIn(f"query pwd=r00t DROP USER IF EXISTS '{name}'@'%'", lines)
        self.assertEqual(self.read('grant'), OWN_GRANT + '\n')

    def test_a_table_is_dropped_by_the_account_on_its_database_alone(self):
        result, lines = self.run_script(engineservices.sites_db_drop_table('bob_wp', 'wp_posts', 'bob_app'))
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual(self.read('imported'), 'DROP TABLE IF EXISTS `wp_posts`;\n')
        self.assertTrue(any(line.endswith(' --user=bob_app -- bob_wp') and line.startswith('import pwd=') for line in lines))
        self.assertFalse([line for line in lines if line.startswith('import pwd=r00t')])
        self.assertTrue(self.restored(lines))
        self.assertEqual(self.read('grant'), OWN_GRANT + '\n')


@unittest.skipUnless(shutil.which('bash'), 'needs bash')
class DumpScriptTest(unittest.TestCase):
    """The dump script against a stand-in mariadb and mariadb-dump: the account root makes, what it is granted, who
    dumps, and that the account goes whatever the dump does."""

    def setUp(self):
        self.stub = tempfile.mkdtemp(prefix='broker-dump-')
        os.mkdir(os.path.join(self.stub, 'bin'))
        for name, body in (('mariadb', STUB_MARIADB), ('mariadb-dump', DUMP)):
            path = os.path.join(self.stub, 'bin', name)
            with open(path, 'w') as f:
                f.write(body)
            os.chmod(path, 0o755)

    def tearDown(self):
        shutil.rmtree(self.stub)

    def flag(self, name, content=''):
        with open(os.path.join(self.stub, name), 'w') as f:
            f.write(content)

    def run_dump(self, name='bob_wp', only=''):
        env = {'PATH': os.path.join(self.stub, 'bin') + ':' + os.environ['PATH'], 'STUB': self.stub,
               'MYSQL_ROOT_PASSWORD': 'r00t'}
        result = subprocess.run(['bash', '-c', engineservices.dump_as(name, only)], env=env, capture_output=True,
                                timeout=30)
        with open(os.path.join(self.stub, 'log')) as f:
            return result, f.read().splitlines()

    @staticmethod
    def account(lines):
        created = next(line for line in lines if line.startswith("stdin pwd=r00t CREATE USER 'pa.dump."))
        return created.split("'")[1], created.rsplit("IDENTIFIED BY '", 1)[1].rstrip("'")

    def test_a_temporary_account_granted_only_what_a_dump_reads_dumps_the_database_and_is_dropped(self):
        result, lines = self.run_dump()
        self.assertEqual(result.returncode, 0, result.stderr)
        name, password = self.account(lines)
        self.assertRegex(name, r'\Apa\.dump\.[0-9a-f]{16}\Z')
        self.assertRegex(password, r'\A[A-Za-z0-9]{32}\Z')
        self.assertIn(f"query pwd=r00t GRANT SELECT, SHOW VIEW, TRIGGER, LOCK TABLES, EVENT, SHOW CREATE ROUTINE "
                      f"ON `bob\\_wp`.* TO '{name}'@'%'", lines)
        self.assertIn(f'dump pwd={password} --single-transaction --no-tablespaces --routines --triggers --events '
                      f'--user={name} -- bob_wp', lines)
        self.assertIn('dump env root=unset stub=unset', lines)
        self.assertEqual(lines[-1], f"query pwd=r00t DROP USER IF EXISTS '{name}'@'%'")
        self.assertEqual(result.stdout.decode(), 'CREATE DEFINER=`root`@`localhost` PROCEDURE p() SELECT 1;\n')

    def test_nothing_is_granted_on_another_database_or_globally(self):
        result, lines = self.run_dump('abc__app')
        self.assertEqual(result.returncode, 0, result.stderr)
        grants = [line for line in lines if ' GRANT ' in line]
        self.assertEqual(len(grants), 1)
        self.assertIn(' ON `abc\\_\\_app`.* TO ', grants[0])
        self.assertNotIn('ALL', grants[0])
        self.assertFalse([line for line in lines if 'ON *.*' in line])

    def test_a_table_is_dumped_alone_with_its_triggers(self):
        result, lines = self.run_dump(only='wp_posts')
        self.assertEqual(result.returncode, 0, result.stderr)
        name, password = self.account(lines)
        self.assertIn(f'dump pwd={password} --single-transaction --no-tablespaces --user={name} -- bob_wp wp_posts', lines)

    def test_the_dump_client_never_signs_in_as_root(self):
        result, lines = self.run_dump()
        self.assertEqual(result.returncode, 0, result.stderr)
        dumps = [line for line in lines if line.startswith('dump pwd=')]
        self.assertEqual(len(dumps), 1)
        self.assertNotIn('r00t', dumps[0])
        self.assertNotIn('root', dumps[0])

    def test_a_failed_or_killed_dump_still_drops_the_account_and_fails_with_its_code(self):
        for flag, code in (('dump-exit', 3), ('dump-kill', 137)):
            with self.subTest(flag=flag):
                for stale in ('log', 'dump-exit', 'dump-kill'):
                    if os.path.exists(os.path.join(self.stub, stale)):
                        os.remove(os.path.join(self.stub, stale))
                self.flag(flag, '3' if flag == 'dump-exit' else '')
                result, lines = self.run_dump()
                self.assertEqual(result.returncode, code)
                name, _ = self.account(lines)
                self.assertEqual(lines[-1], f"query pwd=r00t DROP USER IF EXISTS '{name}'@'%'")

    def test_an_account_that_could_not_be_dropped_fails_the_dump_and_says_so(self):
        self.flag('drop-fails')
        result, _ = self.run_dump()
        self.assertEqual(result.returncode, 1)
        self.assertIn(b'was not dropped', result.stderr)

    def test_each_dump_has_its_own_account(self):
        names = set()
        for _ in range(2):
            os.remove(os.path.join(self.stub, 'log')) if os.path.exists(os.path.join(self.stub, 'log')) else None
            names.add(self.account(self.run_dump()[1])[0])
        self.assertEqual(len(names), 2)


if __name__ == '__main__':
    unittest.main()

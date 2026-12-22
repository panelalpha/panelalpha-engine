# Databases

Each project can have its own MySQL and PostgreSQL databases and database logins, on the engine's two database servers. The two work the same way: a database, a login, and permission for that login on that database. Everything on this page about MySQL holds for PostgreSQL too, except where [PostgreSQL](#postgresql) says otherwise.

Ask your assistant rather than opening a MySQL shell as root. The engine tracks what it created, applies the project's naming rules and counts it against the project's plan limits. None of that happens if you create things by hand.

## Creating a database

```text
Create a MySQL database named shop on this project, create a user for it,
and grant that user access.
```

Three things happen: the database is created, a login is created and that login is given permission to use that database. **All three are needed.** A newly created database user has no access to anything until permissions are granted, which is the usual reason a fresh setup fails to connect.

## Two things that catch everyone out

**1. The names get a prefix.** Ask for `shop` and you get something like `myshop_shop`. Every project has its own prefix so two projects can both have a database called `shop` without colliding.

**Give your application the prefixed name the engine reports back**, not the short name you asked for. "Unknown database 'shop'" is almost always this.

**2. The database host is not `localhost`.** Your application runs in its own container; the database server runs elsewhere. `localhost` and `127.0.0.1` inside your application point at your application, where there is no database.

```text
Give me the MySQL connection details for this project.
```

Use the host and port that comes back, in your application's environment variables: [Environment variables](projects.md#environment-variables).

## phpMyAdmin

To browse a database in a web interface, ask for a sign-on link. A new install exposes that. If the assistant cannot give you one, those tools have been turned off: [Decide what the assistant may do](../04-connecting-your-ai/your-assistant.md#decide-what-the-assistant-may-do).

```text
Give me a phpMyAdmin sign-on link for this project.
```

You get a URL that logs you straight in. **It expires after five minutes.** Do not bookmark it. When it stops working, ask for a new one, which takes a second. A suspended project gets no sign-on link.

phpMyAdmin opens on the project's main domain. On a free `panelalpha.online` address an **import never gets through**: PanelAlpha Online's proxy, in front of that name, does not pass a `multipart/form-data` body on (the way a browser sends a file), so the POST hangs until the browser gives up and phpMyAdmin ends with "Some error occurred while getting SQL debug info. Error text: error (rejected)". It is not phpMyAdmin's alone: **every upload on such a name fails the same way**: a media file in WordPress, any form that posts a file. Pages, downloads and a form that posts only plain fields work. To upload, use a name that points straight at this server: [Troubleshooting](#troubleshooting).

## Renaming a database

```text
Rename the database shop on this project to store.
```

The new name gets the project's prefix, like any new database. The data is moved, every user keeps the access it had and the old name disappears. If anything fails along the way, the old database is kept as it was. A WordPress site on a traditional PHP project is pointed at the new name for you. Update any other application to the new prefixed name afterwards, and rebuild.

A database that holds only tables is renamed in one quick step. **A database that also holds views, triggers, stored routines or events is copied instead, and for that time its users lose access to the old name and their open connections are closed.** A write from your application during the copy fails with an error, so nothing is lost without a sign. Access is put back if the rename fails. Do it when the site is quiet.

The application database that the engine creates for a container project (its name ends in `app`) cannot be renamed. A name that another database of the project already uses is refused. So is a rename while a push between the project and its staging copy is running, and a push while a rename is running.

## Exporting a database

```text
Export the database shop on this project to a file.
```

You get `~/exports/<database>-<timestamp>.sql.gz`, a gzip dump of that one database, as the project's own file. It is owned by the project's account and readable by it alone, so it counts against the project's disk space, and you download it the same way as any other file of the project: over SFTP, or with `pae project:file:download`. One table only:

```text
Export only the wp_posts table of the database shop on this project.
```

The export runs as a task, so it needs a project that is not deploying or busy with another job, and it holds the project's deploy lock while the dump is read: a rename, a push or a deploy that would move the data is refused until it finishes. An export that fails leaves no file behind, and one that would not fit on the disk is refused before it starts. Delete the dumps you no longer need: the engine does not remove them.

A dump holds your application's data, so the `mysql_database_export` tool is offered from the modify permission mode. Read-only access cannot take a dump.

## Copies of a project

On a traditional PHP project, a staging copy or a clone brings the databases with it, under the new project's prefix, with new users and passwords and the same permissions. A push between the two replaces the databases on the other side, or only the tables you pick, and keeps that side's users and passwords. Tables whose structure differs only in their AUTO_INCREMENT counter count as the same. A push with an empty list of tables is refused: leave the list out to push the whole database. A table push takes up to 500 tables, needs the databases to be part of the push, and is refused on a container project. On a container project, a staging copy or a clone copies every MySQL database under the new prefix. Each user keeps its password, and the copy's files and environment variables name the copied databases. A push that carries the files names the other side's own databases again, and carries no data of the databases beside the application's. See [Staging](projects.md#staging) and [Cloning](projects.md#cloning).

## Limits

Passwords must be at least 8 characters, without a tab, a line break or another control character. Changing a user's password ends the connections it has open, so nothing keeps working on the old one. Changing the password of the user a project's WordPress connects as (`DB_USER` in its `wp-config.php`) sets `DB_PASSWORD` there as well, so the site keeps working; when `wp-config.php` cannot be written, the password stays as it was. Each project's plan caps how many databases it may have. Each MySQL user may hold 50 connections at once, so one busy or broken site cannot take every connection of the server the projects share (`SITES_DB_MAX_CONNECTIONS` in `.env`, 300 by default); the 51st is refused with MySQL error 1226.

The list of a project's databases shows the size of each one.

## Deleting

**Deleting a database removes every table and row in it, and there is no undo.** The project's database users stay but lose access to it. Deleting a database user ends its password at once, so an application that still uses it starts failing; the databases and their data stay. Taking a user's access to a database away has the same effect for that database. The assistant says what will be lost and asks you to confirm before each of these.

## When your application needs a database at deploy time

Some applications cannot start without a database and cannot ask for one interactively. For well-known applications the engine recognises, it creates one during the deploy automatically.

For a general repository, it will not guess. Create the database first, then give your application its details as environment variables: [Environment variables](projects.md#environment-variables).

## Troubleshooting

**"Unknown database" or "database does not exist".**
You gave the application the short name instead of the prefixed name the engine returned. See [above](#two-things-that-catch-everyone-out).

**"Cannot connect to MySQL server".**
Your application is pointed at `localhost`. Ask the assistant for the connection details and use the host it gives you.

**"Access denied for user".**
The user exists but has no permission on that database, or the password does not match. Ask the assistant to grant access, or reset the password.

**The application cannot log in after a rebuild, and used to work.**
The database still holds the password it was first created with, while your application now has a different one. Changing the environment variable does not change the password inside the database. See [Reading errors](../02-getting-started/reading-errors.md).

**A rename is refused.**
The name is already used by another database of the project, is reserved or is too long once the prefix is added. A container project's own application database (ending in `app`) cannot be renamed.

**"Database limit reached".**
The project has used up its plan's database allowance. Either raise the limit ([Limits](projects.md#limits)) or delete a database it no longer needs.

**phpMyAdmin gives a 404, or loops back to the login page.**
The sign-on link has expired. They last five minutes. Ask for a fresh one. If a new link does the same, the project's database user is missing; recreate it, then request the link again.

**An upload fails on a `panelalpha.online` address.**
In phpMyAdmin an import ends with "Some error occurred while getting SQL debug info. Error text: error (rejected)"; a media file in WordPress spins and then fails; the engine's log of that name holds no request that carried the file. PanelAlpha Online's proxy, in front of every `panelalpha.online` name, does not pass a request whose body is `multipart/form-data` on (the way a browser sends a file), so the POST hangs until the browser gives up and the site never sees it. Every upload there fails for that reason, not only phpMyAdmin's: a page, a download and a form that posts plain fields without a file, work. Add a name that points straight at this server (a domain you own, or a `panelalpha.direct` name for it: [Adding your own domain](domains-and-ssl.md#adding-your-own-domain)), make it the project's main domain ([Moving a project to another domain](domains-and-ssl.md#moving-a-project-to-another-domain-or-https-port)), and upload there, where the same file goes through at once.

## More requests to try

**Mode** is the lowest permission mode that allows it: read, modify or full ([Decide what the assistant may do](../04-connecting-your-ai/your-assistant.md#decide-what-the-assistant-may-do)). Examples assume a project named `tshop`.

**A working database**

```text
Create a MySQL database named shop on tshop, create a user shopuser for it with
a strong password, and give that user full access. Then give me the details my
application needs.
```

Mode: modify. Tools: `mysql_database_create`, `mysql_user_create`, `mysql_privileges_set`, `mysql_server_info`. Check: the database and user names come back with the project's prefix, and the assistant hands over those prefixed names and the host and port, not `localhost`.

**Look at what exists**

```text
List the databases and database users of tshop. Show the details of the
database shop and of the user shopuser, and what shopuser may do on shop.
```

Mode: read. Tools: `mysql_database_list`, `mysql_database_get`, `mysql_user_list`, `mysql_user_get`, `mysql_privileges_get`. Check: the privileges read back as the ones granted when the database was created.

**Narrow, then remove, access**

```text
Make shopuser read-only on shop. Then take all its access to shop away.
```

Mode: full. Tools: `mysql_privileges_set` with a read-only list, `mysql_privileges_get`, `mysql_privileges_revoke`. Check: after the first call the user can read and not write. After the revoke the user exists and has no access.

**Password and name of a user**

```text
Change the password of shopuser to a new strong one, rename the user to
shopowner, and tell me what my application must change.
```

Mode: modify. Tools: `mysql_user_change_password`, `mysql_user_rename`. Check: the assistant says the application's settings must be updated and a rebuild is needed, and that changing the variable alone does not change the password inside the database. A password under 8 characters is refused.

**Browse in phpMyAdmin**

```text
Give me a phpMyAdmin sign-on link for tshop.
```

Mode: modify. Tools: `phpmyadmin_sso_token_create`. Check: the link logs in straight away and the assistant says it expires after five minutes.

**The limit**

```text
Set tshop's database limit to 1, then create a second database.
```

Mode: modify. Tools: `project_update`, `mysql_database_create`. Check: the second database is refused as "limit reached", and the assistant points at raising the limit or deleting one.

**Rename a database**

```text
Rename the database shop on tshop to store. Then list its databases and what
shopuser may do on store.
```

Mode: full. Tools: `mysql_database_rename` with `new_dbname`, `task_get`, `mysql_database_list`, `mysql_privileges_get`. Check: the rename runs as a task, the new name has the project's prefix, shopuser keeps its access on the new name, and the old name is gone. On a container project the application's own database (ending in `app`) is refused.

**Rename and push do not overlap**

```text
Rename the database shop on tphpsite to store while a push to its staging copy
is running.
```

Mode: full. Tools: `mysql_database_rename`, `project_push`, `task_get`. Check: while the push runs the rename is refused as busy, and the other way round. Skip when you cannot start both within the push's run time.

**Push selected tables**

```text
Pick one table of a database on tphpsite and push only that table to
tphpstage. Then try to push with an empty list of tables.
```

Mode: modify. Tools: `project_push` with `tables`. Check: only that table is replaced on the other side, and the empty list is refused with nothing replaced.

**Database size**

```text
How big is each database of tshop?
```

Mode: read. Tools: `mysql_database_list`. Check: a database that holds data reports a size above 0, not 0.

**Import a dump**

```text
Upload shop.sql to tshop and import it into the database shop. Then list the
tables it holds.
```

Mode: modify. Tools: `file_upload`, `mysql_database_import`, `task_get`. Check: the import runs as a task and finishes, the dump's tables are in shop and a file outside the project's home, or a database of another project, is refused before anything runs. The dump is read as the project's own account and imported with the project's phpMyAdmin account, which every DEFINER in it is given to and which holds only the database being imported into until the import ends, so it cannot reach another database, of this project or another; a file the account cannot read fails the task naming the file; a compressed `.sql.gz` has to be unpacked first, which `file_unzip` does. A dump that runs `LOAD DATA LOCAL INFILE` fails by name: an import reads no file of the server. The task's log lists the tables with their rows and the warnings MySQL gave.

**Export a database**

```text
Export the database shop on tshop to a file, then download it.
```

Mode: modify. Tools: `mysql_database_export` with `dbname`, `task_get`, `file_download`. Check: the task finishes with a `~/exports/<database>-<timestamp>.sql.gz` path, its size and its sha256, the file is listed in the project's files, and the assistant says it counts against the project's disk space.

**Remove**

```text
Delete the user shopowner and the database shop from tshop.
```

Mode: full. Tools: `mysql_user_delete`, `mysql_database_delete`, `mysql_database_list`. Check: the assistant asks first, and both are gone from the lists.

## PostgreSQL

PostgreSQL is off until the server's operator turns it on with `pae configure pgsql` (or `pae pgsql:enable`). Until then every PostgreSQL request, and every `pgsql_*` assistant tool, is refused with `pgsql_not_enabled` and a hint naming `pae pgsql:enable`. An Engine that has PostgreSQL databases at all lists `pgsql_databases` in the `features` of GET /system/info.

```text
Create a PostgreSQL database named app on this project, create a user for it,
give that user full access, and give me the connection details.
```

The names get the same prefix as MySQL ones, the same plan rules apply with a limit of their own (`pgsql_databases_limit`), and the same three steps are needed. The host the engine reports, `database-pgsql.shared-hosting.palocal` on port 5432, resolves inside your project's applications only: every deploy pins it there.

What is different:

- **Full access means acting as the database's owner.** A user given `ALL PRIVILEGES` can create, change and drop anything in the database, and what it creates belongs to the database rather than to that user, so a second user with full access can use it too. Anything less is a list of `SELECT`, `INSERT`, `UPDATE`, `DELETE`, `TRUNCATE`, `REFERENCES`, `TRIGGER` and `TEMPORARY`, applied to the tables of the `public` schema, including tables created there later.
- **A database name is at most 57 characters**, the prefix included, and a user name at most 63.
- **Renaming a database ends the sessions open on it.** PostgreSQL refuses to rename a database anyone is connected to. Point your application at the new name and rebuild.
- **Deleting a user keeps its tables.** Whatever it still owns is handed to the database it is in.
- **A staging copy or a clone copies the PostgreSQL databases of every project**, container projects included, under the new prefix. Its users keep the passwords they have on the original. On a container project, the copy's files and environment variables are changed to the copied, prefixed names, so the copy uses its own databases. That password is still the original's, so anyone who can read the copy's files can also sign in as the original's user. A push that carries the files changes the names back to the other side's own, for the databases and users that side has. A database and the users with access to it are renamed together, and only when the other side has each of those users, with access to its own database and the same password; a name the other side calls two different things, as when only a database was renamed there and its user had the same name, is left too. The push's warnings say which names were left and why. A staging copy made before engine 2.5.5 still names the original's databases until you change its settings. **On a traditional PHP project, your application's settings are not rewritten**: until you change the copy's settings to the copied, prefixed names, the copy keeps using the original's databases. A push replaces the PostgreSQL databases on the other side and keeps that side's users and their access; picking single tables applies to MySQL only. Filling an empty project with a copy of one that has PostgreSQL databases is refused with `copy_pgsql_unsupported` unless `copy_databases` is false.
- **Backups include them**, as items of their own, and the backup's manifest lists them under `pgsql` with what each user holds on them (no passwords). To restore one alone, name it under `pgsql_databases`: `databases` names MySQL ones. A backup holding a PostgreSQL database can only be restored into the project it was taken from: restoring it into a new project, from a live project, a kept backup or a backup store, is refused with `restore_into_pgsql_unsupported`, and a project with PostgreSQL databases cannot be written as a template (`template_pgsql_unsupported`). A project deleted with `keep_backups` keeps such backups, and its PostgreSQL databases go with it. Database snapshots taken before a redeploy are MySQL only.
- There is no web interface like phpMyAdmin for PostgreSQL.

Every project's databases share one PostgreSQL server, and PostgreSQL shows a user connected to one of its databases the names of every database and user on the server. Nobody can connect to another project's database or read its data.

## From the server

`pae mysql:database:export {project} {database}` writes the same dump, and `--table=` narrows it to one table. Everything else about databases is asked of your assistant, or done in phpMyAdmin.

The PostgreSQL server is the `sites-pgsql` container, in the `pgsql` compose profile only. `pae configure pgsql` turns it on: it adds `pgsql` to `COMPOSE_PROFILES` in `.env`, so updates and reboots keep the container running, starts it and opens the API once it answers. Turning it off stops and removes the container and keeps its data volume; it is refused while any project still has a PostgreSQL database or user. Its `postgres` password is `USERS_PGSQL_ROOT_PASSWORD` in `.env`, which the installer generates; `SITES_PGSQL_SHARED_BUFFERS` (16MB) and `SITES_PGSQL_MAX_CONNECTIONS` (200) size it.

#!/usr/bin/env python3
"""Checks the SQL of the application before it reaches a server.

Two things are checked:

1. The name of a foreign key must be unique in the whole database. MySQL
   stores it in the data dictionary, not in the table, so two tables that
   carry the same name make the second CREATE TABLE fail with
   "Duplicate key on write or update" (errno 121) - and the installation
   stops there.

2. The SQLite schema and the MySQL schema must know the same tables. The
   SQLite schema is generated from the MySQL one; a table that is only in
   one of them is a table the other database never gets.

    python3 tests/sqlcheck.py

Exits non-zero when something is wrong.
"""
import os
import re
import sys

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
SQL_DIR = os.path.join(ROOT, "sql")
MIGRATIONS = os.path.join(SQL_DIR, "migrations")


def mysql_files():
    """The MySQL schema and every MySQL migration, in the order they run."""
    files = [os.path.join(SQL_DIR, "schema.mysql.sql")]
    if os.path.isdir(MIGRATIONS):
        for name in sorted(os.listdir(MIGRATIONS)):
            # The SQLite variant of a migration is a different file: it is
            # never sent to a MySQL server.
            if name.endswith(".sql") and not name.endswith(".sqlite.sql"):
                files.append(os.path.join(MIGRATIONS, name))
    return files


def constraints(path):
    """Every foreign key of every table of a file: {constraint: {tables}}."""
    text = open(path, encoding="utf-8").read()
    found = {}

    # A constraint that is added with an ALTER statement counts as well.
    # These are read from the whole file: an ALTER belongs to the table it
    # names, not to the table that happens to stand above it.
    alters = re.findall(r"ALTER TABLE `([^`]+)` ADD CONSTRAINT `([^`]+)`", text)
    for table, name in alters:
        found.setdefault(name, set()).add(table)

    # The ALTER statements are taken out, so their constraints are not read
    # a second time as if they belonged to the table above them.
    text = re.sub(r"ALTER TABLE `[^`]+`[^;]*;", "", text)

    # The constraints inside the CREATE TABLE statements.
    parts = re.split(r"CREATE TABLE IF NOT EXISTS `([^`]+)`", text)
    for index in range(1, len(parts), 2):
        table, body = parts[index], parts[index + 1]
        for name in re.findall(r"CONSTRAINT `([^`]+)` FOREIGN KEY", body):
            found.setdefault(name, set()).add(table)
    return found


def tables(path, quote):
    text = open(path, encoding="utf-8").read()
    pattern = r"CREATE TABLE IF NOT EXISTS %s([^%s]+)%s" % (quote, quote, quote)
    return set(re.findall(pattern, text))


def portable_syntax(path):
    """The statements that MySQL and MariaDB do not accept.

    The migrations are written by hand, and the SQLite build of the test
    suite never sees them. A statement that only another database accepts
    is therefore found the hard way: on the server of a customer, in the
    middle of an installation. These three rules catch them here.

      CREATE INDEX ... WHERE ...      a partial index - PostgreSQL syntax.
                                   MySQL and MariaDB refuse it.
      ADD COLUMN IF NOT EXISTS       a MariaDB extension. MySQL refuses it.
      CREATE INDEX IF NOT EXISTS     a MariaDB extension. MySQL refuses it.

    The installer treats a statement the schema already satisfies as done,
    so the plain form of these statements works on every engine.
    """
    text = open(path, encoding="utf-8").read()
    problems = []

    for match in re.finditer(r"CREATE\s+(UNIQUE\s+)?INDEX[^;]*?;", text, re.IGNORECASE | re.DOTALL):
        statement = match.group(0)
        if re.search(r"\bWHERE\b", statement, re.IGNORECASE):
            problems.append(("a partial index (WHERE) is PostgreSQL syntax", " ".join(statement.split())[:90]))

    for match in re.finditer(r"ADD COLUMN IF NOT EXISTS\s+`([^`]+)`", text, re.IGNORECASE):
        problems.append(("ADD COLUMN IF NOT EXISTS is a MariaDB extension", match.group(1)))

    for match in re.finditer(r"CREATE\s+(?:UNIQUE\s+)?INDEX IF NOT EXISTS\s+`([^`]+)`", text, re.IGNORECASE):
        problems.append(("CREATE INDEX IF NOT EXISTS is a MariaDB extension", match.group(1)))

    return problems


def main():
    print("Checking the SQL of the application ...")

    # 1. The names of the foreign keys.
    owners = {}
    for path in mysql_files():
        for name, table_list in constraints(path).items():
            for table in table_list:
                owners.setdefault(name, set()).add(table)

    clashes = {}
    for name, table_list in owners.items():
        if len(table_list) > 1:
            clashes[name] = table_list

    # 2. The tables of the two schemas.
    mysql_tables = tables(os.path.join(SQL_DIR, "schema.mysql.sql"), "`")
    sqlite_path = os.path.join(SQL_DIR, "schema.sqlite.sql")
    sqlite_tables = tables(sqlite_path, '"') if os.path.exists(sqlite_path) else set()

    print(f"Foreign key names       : {len(owners)}")
    print(f"Tables in the MySQL file: {len(mysql_tables)}")
    print(f"Tables in the SQLite file: {len(sqlite_tables)}")

    failed = False

    if clashes:
        failed = True
        print(f"\nForeign key names used on more than one table: {len(clashes)}")
        for name in sorted(clashes):
            print("  - %-30s %s" % (name, ", ".join(sorted(clashes[name]))))
        print("\n  MySQL keeps the name of a foreign key in the whole database, so the")
        print("  second table with the same name cannot be created (errno 121).")

    only_mysql = mysql_tables - sqlite_tables
    only_sqlite = sqlite_tables - mysql_tables

    # 3. The statements that MySQL and MariaDB do not accept.
    portable_problems = []
    for path in mysql_files():
        for why, what in portable_syntax(path):
            portable_problems.append((os.path.basename(path), why, what))

    if portable_problems:
        failed = True
        print("\nStatements a MySQL server refuses: %d" % len(portable_problems))
        for name, why, what in portable_problems:
            print("  - %-38s %s (%s)" % (name, why, what))
        print("\n  The suite runs on SQLite, so these files are never read by it. A")
        print("  statement that only another database accepts is found on the")
        print("  server of a customer instead.")

    if only_mysql or only_sqlite:
        failed = True
        print(f"\nThe two schemas do not know the same tables.")
        if only_mysql:
            print("  Only in the MySQL schema  : %s" % ", ".join(sorted(only_mysql)))
        if only_sqlite:
            print("  Only in the SQLite schema : %s" % ", ".join(sorted(only_sqlite)))

    if failed:
        return 1

    print("\nEvery foreign key has a name of its own, both schemas know the same tables,")
    print("and every statement of the migrations is one MySQL accepts.")
    return 0


if __name__ == "__main__":
    sys.exit(main())

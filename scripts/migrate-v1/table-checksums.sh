# Sourced by export-v1.sh, import-v2.sh and inventory.sh, which define sites_sql.
#
# One line per tenant table: database, table, row count, checksum. A table with a FLOAT column is checksummed over
# its values as text instead of with CHECKSUM TABLE: mariadb-dump writes a FLOAT with 6 significant digits, so a
# value such as 1.234567 is stored as a slightly different float after the import, while every client still reads
# 1.23457 from both. CHECKSUM TABLE reads the stored bits and would call that table changed.
table_checksums() { # <database list file>
    while IFS= read -r db; do
        sites_sql -N -e "SET SESSION group_concat_max_len = 1048576;
            SELECT t.table_name, COALESCE((
                SELECT GROUP_CONCAT(CONCAT('QUOTE(\`', REPLACE(c.column_name, '\`', '\`\`'), '\`)') ORDER BY c.ordinal_position)
                FROM information_schema.columns c
                WHERE c.table_schema = t.table_schema AND c.table_name = t.table_name
                HAVING SUM(c.data_type = 'float') > 0), '')
            FROM information_schema.tables t
            WHERE t.table_schema = '$db' AND t.table_type = 'BASE TABLE' ORDER BY 1" </dev/null |
            while IFS=$'\t' read -r t columns; do
                printf '%s\t%s\t%s\t%s\n' "$db" "$t" \
                    "$(sites_sql -N -e "SELECT COUNT(*) FROM $(quoted_name "$db").$(quoted_name "$t")" </dev/null)" \
                    "$(table_checksum "$db" "$t" "$columns")"
            done
    done <"$1"
}

table_checksum() { # <database> <table> [<QUOTE() of every column, when the table has a FLOAT column>]
    if [ -z "$3" ]; then
        sites_sql -N -e "CHECKSUM TABLE $(quoted_name "$1").$(quoted_name "$2") EXTENDED" </dev/null | cut -f2
    else
        sites_sql -N -e "SELECT CONCAT('text:', COALESCE(SUM(CRC32(CONCAT_WS(',', $3))), 0)) FROM $(quoted_name "$1").$(quoted_name "$2")" </dev/null
    fi
}

quoted_name() { # <identifier>
    printf '`%s`' "${1//\`/\`\`}"
}

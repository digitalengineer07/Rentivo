"""Offline, local-only conversion of the prefixed Rentivo schema."""
import json
import re
import subprocess
import time


def build_schema(ddl):
    # Keep the auto increment column first in its own index.
    ddl = re.sub(r'CREATE TABLE `(\w+)` \(',r'CREATE TABLE `shared_\1` (\n  tenant_id INT UNSIGNED NOT NULL DEFAULT 0,',ddl)
    ddl = re.sub(r'(PRIMARY KEY |UNIQUE KEY `\w+` |FOREIGN KEY |KEY `\w+` )\(',r'\1(tenant_id,',ddl)
    ddl = ddl.replace('PRIMARY KEY (tenant_id,`id`)', 'PRIMARY KEY (tenant_id,`id`), KEY auto_id (`id`)')
    ddl = re.sub(r'REFERENCES `(\w+)` \(',r'REFERENCES `shared_\1` (tenant_id,',ddl)
    ddl = re.sub(r'CONSTRAINT `', 'CONSTRAINT `scoped_',ddl)
    ddl = ddl.replace(') ENGINE=',', FOREIGN KEY (tenant_id) REFERENCES tenants(tenant_id)) ENGINE=')
    definitions = re.findall(r'CREATE TABLE .*?;\n', ddl, re.S)
    definitions.sort(key=lambda statement: 'FOREIGN KEY (tenant_id,`' in statement)
    return 'SET FOREIGN_KEY_CHECKS=1;\n' + ''.join(definitions)


def convert(local):
    sql = local.sql
    template = local.PRIVATE / 'rentivo-schema.sql'
    ddl = template.read_text()
    tables = re.findall(r'CREATE TABLE `(\w+)`', ddl)
    old = set(sql('SHOW TABLES FROM rentivo').split())
    if old != {'contacts'} | {'w1_'+t for t in tables}:
        raise RuntimeError('Expected exactly one legacy workspace')
    backup = local.PRIVATE/'backups'/f'pre-shared-{time.time_ns()}.sql'
    subprocess.run([local.MYSQL/'mysqldump.exe',*local.LOCAL,'--single-transaction','--hex-blob',
                    '--result-file='+str(backup),'rentivo'],check=True)
    print('Backup',backup,flush=True)
    sql("""USE rentivo;
        CREATE TABLE tenants(tenant_id INT UNSIGNED PRIMARY KEY, db_user VARCHAR(80) BINARY UNIQUE NOT NULL);
        CREATE FUNCTION active_tenant() RETURNS INT UNSIGNED READS SQL DATA SQL SECURITY DEFINER
          RETURN (SELECT tenant_id FROM tenants WHERE db_user=SUBSTRING_INDEX(USER(),'@',1));
        CREATE SQL SECURITY DEFINER VIEW active_workspace AS SELECT tenant_id FROM tenants WHERE tenant_id=active_tenant();""")
    config = local.PRIVATE/'rentivo-1.json'
    if config.exists():
        user = json.loads(config.read_text())['user']
        if not re.fullmatch('maliksync_[a-f0-9]{12}',user):
            raise ValueError('Unexpected account')
        sql(f"INSERT INTO rentivo.tenants VALUES(1,'{user}')")
    ddl = build_schema(ddl)
    sql('USE rentivo;\n'+ddl)
    columns = sql("""SELECT table_name,column_name,is_generated FROM information_schema.columns
        WHERE table_schema='rentivo' AND LEFT(table_name,3)='w1_' ORDER BY table_name,ordinal_position""")
    statements = ['USE rentivo;', "SET sql_mode='NO_AUTO_VALUE_ON_ZERO';"]
    projections = {}
    for table in tables:
        fields = [line.split() for line in columns.splitlines() if line.startswith('w1_'+table+'\t')]
        writable = ','.join(f'`{c}`' for _,c,g in fields if g=='NEVER')
        visible = ','.join(f'`{c}`' for _,c,g in fields)
        projections[table] = visible
        statements.append(f"""
            INSERT INTO shared_{table}(tenant_id,{writable}) SELECT 1,{writable} FROM w1_{table};
            CREATE TRIGGER assign_{table} BEFORE INSERT ON shared_{table} FOR EACH ROW
              SET NEW.tenant_id=COALESCE(active_tenant(),NEW.tenant_id);
            CREATE ALGORITHM=MERGE SQL SECURITY DEFINER VIEW `{table}` AS
              SELECT {visible} FROM shared_{table} WHERE tenant_id=active_tenant() WITH CASCADED CHECK OPTION;
        """)
    # Referenced tables must be populated before child records.
    if not config.exists():
        sql("INSERT INTO rentivo.tenants VALUES(1,'fixture')")
    order = ['users','properties']
    sql(statements[0]+statements[1]+''.join(statements[tables.index(t)+2] for t in order+[t for t in tables if t not in order]))
    counters=sql("SELECT table_name,auto_increment FROM information_schema.tables WHERE table_schema='rentivo' AND LEFT(table_name,3)='w1_' AND auto_increment IS NOT NULL").split()
    for table,value in zip(counters[::2],counters[1::2]):
        sql(f'ALTER TABLE rentivo.shared_{table[3:]} AUTO_INCREMENT={int(value)}')
    def rows(source):
        command = [local.MYSQL/'mysql.exe', *local.LOCAL, '-BN', 'rentivo', '-e', source]
        return sorted(subprocess.check_output(command).splitlines())

    for table, visible in projections.items():
        if rows(f'SELECT * FROM w1_{table}') != rows(f'SELECT {visible} FROM shared_{table} WHERE tenant_id=1'):
            raise RuntimeError('Row mismatch '+table)
    local.local_identity.install(sql)
    for table in ('payments','accounting_events','accounting_receipts','accounting_reversals','auth_audit_logs'):
        for op in ('UPDATE','DELETE'):
            sql(f"""USE rentivo; CREATE TRIGGER protect_{table}_{op} BEFORE {op} ON shared_{table}
                FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Append-only records'""")
    if not config.exists():
        sql("DELETE FROM rentivo.tenants WHERE db_user='fixture'")
    else:
        sql(" ".join(f"REVOKE SELECT,INSERT,UPDATE,DELETE ON rentivo.w1_{table} FROM '{user}'@'127.0.0.1';"
                     for table in tables))
    print('Verified',len(tables),'tables',flush=True)


if __name__=='__main__':
    import local_landlords
    convert(local_landlords)

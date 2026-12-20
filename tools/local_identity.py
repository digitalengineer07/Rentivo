"""Global contact uniqueness for development workspaces on one local MariaDB server."""
import re

REGISTRY = "maliksync_dev_identity"


def install(sql, name, legacy_email=None):
    if not re.fullmatch(r"renter(?:_dev_[0-9]+)?", name):
        raise ValueError("Expected a local workspace")
    sql(f"""
        CREATE DATABASE IF NOT EXISTS {REGISTRY};
        CREATE TABLE IF NOT EXISTS {REGISTRY}.contacts (
            owner_key VARCHAR(96) CHARACTER SET ascii PRIMARY KEY,
            email_key BINARY(32) UNIQUE,
            phone_key BINARY(32) UNIQUE
        ) ENGINE=InnoDB;
        CREATE TABLE IF NOT EXISTS {name}.mobile_owner_contacts (
            admin_id INT PRIMARY KEY, email VARCHAR(254) NOT NULL, phone VARCHAR(16)
        ) ENGINE=InnoDB;
    """)
    if legacy_email:
        encoded = legacy_email.encode().hex()
        sql(f"""INSERT INTO {name}.mobile_owner_contacts(admin_id,email)
            SELECT a.id,CONVERT(UNHEX('{encoded}') USING utf8mb4) FROM {name}.admin a
            LEFT JOIN {name}.landlord_profiles l ON l.admin_id=a.id
            LEFT JOIN {name}.mobile_owner_contacts m ON m.admin_id=a.id
            WHERE l.admin_id IS NULL AND m.admin_id IS NULL
              AND a.id=(SELECT MIN(admin_id) FROM {name}.landlord_codes)""")
    for table, pk in [('users','id'), ('landlord_profiles','admin_id'), ('mobile_owner_contacts','admin_id')]:
        owner = f"CONCAT('{name}:{table}:',NEW.{pk})"
        digits = "REGEXP_REPLACE(COALESCE(NEW.phone,''),'[^0-9]','')"
        email = "UNHEX(SHA2(NULLIF(LOWER(TRIM(NEW.email)),''),256))"
        phone = f"UNHEX(SHA2(NULLIF(RIGHT({digits},10),''),256))"
        # The table has its own unique indexes. The write participates in the
        # original InnoDB transaction and rolls back with the account change.
        insert = f"INSERT INTO {REGISTRY}.contacts(owner_key,email_key,phone_key) VALUES({owner},{email},{phone})"
        update = f"UPDATE {REGISTRY}.contacts SET email_key={email},phone_key={phone} WHERE owner_key={owner}"
        validate = f"""IF {digits} NOT REGEXP '^(91|0)?[0-9]{{10}}$'
                AND TRIM(COALESCE(NEW.phone,''))<>'' THEN
                SIGNAL SQLSTATE '45000' SET MYSQL_ERRNO=30002,MESSAGE_TEXT='Invalid mobile number';
            END IF;"""
        changed = "NOT (BINARY NEW.email <=> BINARY OLD.email) OR NOT (BINARY NEW.phone <=> BINARY OLD.phone)"
        sql(f"""USE {name};
DELIMITER //
CREATE TRIGGER IF NOT EXISTS contact_{table}_insert AFTER INSERT ON {table} FOR EACH ROW
BEGIN
    DECLARE EXIT HANDLER FOR 1062 SIGNAL SQLSTATE '45000' SET MYSQL_ERRNO=30001,MESSAGE_TEXT='Contact already registered';
    {validate}
    {insert};
END//
CREATE TRIGGER IF NOT EXISTS contact_{table}_update AFTER UPDATE ON {table} FOR EACH ROW
BEGIN
    DECLARE EXIT HANDLER FOR 1062 SIGNAL SQLSTATE '45000' SET MYSQL_ERRNO=30001,MESSAGE_TEXT='Contact already registered';
    IF {changed} THEN
        {validate}
        {update};
    END IF;
END//
CREATE TRIGGER IF NOT EXISTS contact_{table}_delete AFTER DELETE ON {table} FOR EACH ROW
DELETE FROM {REGISTRY}.contacts WHERE owner_key={owner.replace('NEW.', 'OLD.')}//
DELIMITER ;
INSERT INTO {REGISTRY}.contacts(owner_key,email_key,phone_key)
SELECT {owner},{email},{phone} FROM {table} AS NEW
WHERE NOT EXISTS (SELECT 1 FROM {REGISTRY}.contacts c WHERE c.owner_key={owner});
""")

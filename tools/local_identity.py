"""Global contact uniqueness for development workspaces on one local MariaDB server."""
import re

REGISTRY = "rentivo"


def install(sql):
    for table, pk in [('users','id'), ('landlord_profiles','admin_id'), ('mobile_owner_contacts','admin_id')]:
        owner = f"CONCAT(IF(NEW.tenant_id=1,'renter',CONCAT('renter_dev_',NEW.tenant_id)),':{table}:',NEW.{pk})"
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
        sql(f"""USE rentivo;
DELIMITER //
CREATE TRIGGER IF NOT EXISTS shared_contact_{table}_insert AFTER INSERT ON shared_{table} FOR EACH ROW
BEGIN
    DECLARE EXIT HANDLER FOR 1062 SIGNAL SQLSTATE '45000' SET MYSQL_ERRNO=30001,MESSAGE_TEXT='Contact already registered';
    {validate}
    {insert};
END//
CREATE TRIGGER IF NOT EXISTS shared_contact_{table}_update AFTER UPDATE ON shared_{table} FOR EACH ROW
BEGIN
    DECLARE EXIT HANDLER FOR 1062 SIGNAL SQLSTATE '45000' SET MYSQL_ERRNO=30001,MESSAGE_TEXT='Contact already registered';
    IF {changed} THEN
        {validate}
        {update};
    END IF;
END//
CREATE TRIGGER IF NOT EXISTS shared_contact_{table}_delete AFTER DELETE ON shared_{table} FOR EACH ROW
DELETE FROM {REGISTRY}.contacts WHERE owner_key={owner.replace('NEW.', 'OLD.')}//
DELIMITER ;
INSERT INTO {REGISTRY}.contacts(owner_key,email_key,phone_key)
SELECT {owner},{email},{phone} FROM shared_{table} AS NEW
WHERE NOT EXISTS (SELECT 1 FROM {REGISTRY}.contacts c WHERE c.owner_key={owner});
""")

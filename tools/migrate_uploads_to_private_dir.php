<?php
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
$options=getopt('', ['database:','backup:','web-root:','check']);
$db=$options['database'] ?? '';
$backup=$options['backup'] ?? '';
$web=realpath($options['web-root'] ?? '') ?: '';
if (!preg_match('/^[a-zA-Z0-9_]+$/D',$db) || !is_file($backup) || !filesize($backup) ||
    empty($options['web-root']) || !is_dir($web)) {
    fwrite(STDERR,"Use --database=NAME --backup=PATH --web-root=PUBLIC_DIRECTORY [--check]\n"); exit(2);
}
putenv('RMS_DB_NAME='.$db);
$_SERVER['DOCUMENT_ROOT']=$web;
require_once __DIR__.'/../website/db.php';
if (accounting_query($conn,'SELECT DATABASE()')->fetch_row()[0]!==$db) throw new RuntimeException('Database mismatch.');
SecureDocumentAccess::getStorageRoot();
$ws=SecureDocumentAccess::workspace();
$legacy=realpath(__DIR__.'/../website/uploads');
$copied=$verified=$failures=$pending=0;
foreach (SecureDocumentAccess::SOURCES as [$table,$ownerCol,$column,$category]) {
    $exists=$conn->query("SHOW COLUMNS FROM $table LIKE '$column'");
    if (!$exists || !$exists->num_rows) {
        if ($conn->errno && $conn->errno!==1146) throw new RuntimeException('Unable to inspect source schema.');
        continue;
    }
    $rows=accounting_query($conn,"SELECT DISTINCT $ownerCol AS renter,$column AS source FROM $table WHERE $column IS NOT NULL AND $column<>''");
    foreach ($rows as $row) {
        $owner=(int)$row['renter'];
        if ($column==='profile_pic' && $row['source']==='assets/img/default-avatar.png') continue;
        $source=SecureDocumentAccess::logical($row['source'],$category);
        $created=null;
        try {
            if (!$source) throw new RuntimeException('Invalid legacy pointer');
            $state=accounting_atomic($conn,function () use ($conn,$owner,$source,$category,$ws,$options,$legacy,&$created) {
                if (!accounting_query($conn,"SELECT id FROM users WHERE id=$owner FOR UPDATE")->num_rows) throw new RuntimeException('Missing owner');
                $lookup=$conn->prepare('SELECT relative_path,sha256 FROM private_documents WHERE workspace_slug=? AND renter_id=? AND source_path=? FOR UPDATE');
                $lookup->bind_param('sis',$ws,$owner,$source); $lookup->execute();
                $record=$lookup->get_result()->fetch_assoc();
                $suffix=str_replace('/',DIRECTORY_SEPARATOR,substr($source,8));
                $old=$legacy ? $legacy.DIRECTORY_SEPARATOR.$suffix : '';
                if ($old && file_exists($old) && (is_link($old) || realpath($old)!==$old)) throw new RuntimeException('Unsafe legacy file');
                if ($record) {
                    $digest=hash_file('sha256',SecureDocumentAccess::physical($record['relative_path']));
                    if ($record['sha256']!==$digest || (is_file($old) && hash_file('sha256',$old)!==$digest)) throw new RuntimeException('Checksum mismatch');
                    return 'verified';
                }
                if (!$old || !is_file($old)) throw new RuntimeException('Legacy file missing');
                $ext=match ((new finfo(FILEINFO_MIME_TYPE))->file($old)) {
                    'image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp','application/pdf'=>'pdf',
                    default=>throw new RuntimeException('Unsupported legacy MIME'),
                };
                if (isset($options['check'])) return 'pending';
                $name=bin2hex(random_bytes(16)).'.'.$ext;
                $created=SecureDocumentAccess::directory($category,true).DIRECTORY_SEPARATOR.$name;
                if (!copy($old,$created) || !chmod($created,0600)) throw new RuntimeException('Private copy failed');
                $digest=hash_file('sha256',$old);
                if ($digest!==hash_file('sha256',$created)) throw new RuntimeException('Copy verification failed');
                SecureDocumentAccess::register($conn,$owner,$category.'/'.$name,$source,$digest,null);
                return 'copied';
            });
            if ($state==='copied') $copied++; elseif ($state==='verified') $verified++; else $pending++;
        } catch (Throwable $e) {
            if ($created && is_file($created)) unlink($created);
            fwrite(STDERR,"Review $table.$column for renter $owner: ".$e->getMessage()."\n");
            $failures++;
        }
    }
}
echo "Copied $copied, verified $verified, pending $pending, errors $failures.\n";
exit($failures ? 1 : 0);

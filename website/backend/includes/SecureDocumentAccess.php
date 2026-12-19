<?php
declare(strict_types=1);
require_once __DIR__ . '/api_auth.php';

final class SecureDocumentAccess {
    public const SOURCES = [
        ['users','id','profile_pic','profiles'], ['users','id','aadhaar_file','aadhaar'],
        ['users','id','agreement_document','agreements'], ['users','id','electricity_document','documents'],
        ['documents','user_id','file_path','documents'], ['queries','user_id','attachment','queries'],
        ['electricity','user_id','bill_file','bills'], ['electricity','user_id','meter_screenshot','meter_readings'],
        ['electricity','user_id','meter_screenshot_orig','meter_readings'], ['electricity','user_id','meter_screenshot_thumb','meter_readings'],
    ];
    private const TYPES = ['image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp','application/pdf'=>'pdf'];

    public static function workspace(): string {
        $slug = TenantConnectionManager::workspaceSlug();
        if (!preg_match('/^[a-z0-9][a-z0-9-]{0,62}$/D',$slug)) throw new RuntimeException('Missing workspace.');
        return $slug;
    }
    private static function within(string $path, string $root): bool {
        if (DIRECTORY_SEPARATOR === '\\') { $path = strtolower($path); $root = strtolower($root); }
        return $path === $root || str_starts_with($path,rtrim($root,DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR);
    }
    public static function getStorageRoot(): string {
        $dir = getenv('RMS_UPLOAD_DIR');
        $root = $dir ? realpath($dir) : false;
        if (!$root || !is_dir($root)) throw new RuntimeException('Configure an existing private RMS_UPLOAD_DIR.');
        foreach ([dirname(__DIR__,2), $_SERVER['DOCUMENT_ROOT'] ?? '', getenv('RMS_PUBLIC_ROOT') ?: ''] as $public) {
            if ($public !== '' && ($base = realpath($public)) && (self::within($root,$base) || self::within($base,$root))) {
                throw new RuntimeException('Document storage must be separate from the web root.');
            }
        }
        return $root;
    }
    public static function directory(string $category, bool $create=false): string {
        if (!in_array($category,array_column(self::SOURCES,3),true)) throw new InvalidArgumentException('Invalid category.');
        $dir = self::getStorageRoot();
        foreach ([self::workspace(),$category] as $part) {
            $candidate = $dir.DIRECTORY_SEPARATOR.$part;
            if ($create && !is_dir($candidate) && !@mkdir($candidate,0700) && !is_dir($candidate)) throw new RuntimeException('Storage unavailable.');
            if (is_link($candidate) || realpath($candidate) !== $candidate) throw new RuntimeException('Unsafe storage directory.');
            $dir = $candidate;
        }
        return $dir;
    }
    private static function key(): string {
        $secret = getenv('RMS_DOC_SIGNING_SECRET') ?: getenv('RMS_PAYMENT_SECRET');
        if (!is_string($secret) || strlen($secret)<32) throw new RuntimeException('Document signing key unavailable.');
        return $secret;
    }
    private static function b64(string $bytes): string { return rtrim(strtr(base64_encode($bytes),'+/','-_'),'='); }
    private static function validPath(string $path): bool {
        return preg_match('~^([a-z_]+)/[a-f0-9]{32}\.(?:jpg|png|webp|pdf)$~D',$path,$m) === 1 && in_array($m[1],array_column(self::SOURCES,3),true);
    }
    public static function createSignedToken(string $workspace,int $actorId,string $actorRole,int $ownerRenterId,string $relativePath,int $ttlSeconds=60): string {
        if ($workspace !== self::workspace() || $actorId<1 || $ownerRenterId<1 || !in_array($actorRole,['admin','renter'],true) ||
            ($actorRole==='renter' && $actorId!==$ownerRenterId) || !self::validPath($relativePath) || $ttlSeconds<1 || $ttlSeconds>60) {
            throw new InvalidArgumentException('Invalid document grant.');
        }
        $body = self::b64(json_encode(['ws'=>$workspace,'aid'=>$actorId,'role'=>$actorRole,'rid'=>$ownerRenterId,
            'path'=>$relativePath,'exp'=>time()+$ttlSeconds], JSON_THROW_ON_ERROR));
        return $body.'.'.self::b64(hash_hmac('sha256',$body,self::key(),true));
    }
    public static function actor(mysqli $conn): ?array {
        $token = api_request_token();
        if ($token !== '') {
            $identity = api_validate_token($conn,$token);
            if (!$identity || !in_array($identity['role'],['resident','admin'],true) || $identity['workspace_slug'] !== self::workspace()) return null;
            return [(int)$identity['id'],$identity['role']==='resident'?'renter':'admin'];
        }
        if (($_SESSION['workspace_slug'] ?? '') !== self::workspace()) return null;
        if (!empty($_SESSION['admin']) && !empty($_SESSION['admin_id'])) return [(int)$_SESSION['admin_id'],'admin'];
        if (!empty($_SESSION['user_id'])) return [(int)$_SESSION['user_id'],'renter'];
        return null;
    }
    private static function audit(mysqli $conn,?array $actor,int $owner,string $path,string $action): void {
        [$id,$role] = $actor ?? [0,'renter'];
        $ws=self::workspace();
        $ip = auth_peer_ip();
        $stmt=$conn->prepare('INSERT INTO document_access_logs(workspace_slug,actor_id,actor_role,renter_id,document_path,action,ip_address) VALUES(?,?,?,?,?,?,?)');
        if (!$stmt) throw new RuntimeException('Document audit unavailable.');
        $stmt->bind_param('sisisss',$ws,$id,$role,$owner,$path,$action,$ip);
        if (!$stmt->execute()) throw new RuntimeException('Document audit unavailable.');
    }
    public static function logical(string $value,string $category): string {
        if ($value === '' || str_contains($value,"\0") || str_contains($value,'\\') ||
            preg_match('~(?:^|/)\.{1,2}(?:/|$)~',$value)) return '';
        if (!str_contains($value,'/')) $value = "uploads/$category/$value";
        return preg_match('~^uploads/([a-z_]+)/(?:[a-f0-9]{32}/)?[^/]+$~D',$value,$m) && in_array($m[1],array_column(self::SOURCES,3),true) ? $value : '';
    }
    public static function url(mysqli $conn, string $source, int $owner=0, string $category='documents', string $endpoint='view_document.php'): string {
        $source=self::logical($source,$category);
        if (!$source) return '';
        $actor=self::actor($conn);
        if (!$actor) return '';
        if ($actor[1]==='renter') {
            if ($owner && $owner!==$actor[0]) return '';
            $owner=$actor[0];
        }
        if ($owner<1) return '';
        $ws=self::workspace();
        $stmt=$conn->prepare('SELECT relative_path,renter_id FROM private_documents WHERE workspace_slug=? AND source_path=? AND renter_id=?');
        if (!$stmt) throw new RuntimeException('Document migration required.');
        $stmt->bind_param('ssi',$ws,$source,$owner);
        $stmt->execute();
        $rows=$stmt->get_result();
        if ($rows->num_rows!==1) return '';
        $row=$rows->fetch_assoc();
        return $endpoint.'?t='.self::createSignedToken($ws,$actor[0],$actor[1],(int)$row['renter_id'],$row['relative_path']);
    }
    public static function physical(string $relative): string {
        if (!self::validPath($relative)) throw new InvalidArgumentException('Invalid document path.');
        [$category,$file]=explode('/',$relative);
        $dir=self::directory($category);
        $path=$dir.DIRECTORY_SEPARATOR.$file;
        if (is_link($path) || realpath($path)!==$path || !is_file($path)) throw new InvalidArgumentException('Missing document.');
        return $path;
    }
    private static function attached(mysqli $conn,int $owner,string $source): bool {
        $base=basename($source);
        foreach (self::SOURCES as [$table,$ownerField,$column,$category]) {
            $short = $source === "uploads/$category/$base" ? $base : $source;
            $stmt=$conn->stmt_init();
            if (!$stmt->prepare("SELECT 1 FROM $table WHERE $ownerField=? AND BINARY $column IN (?,?) LIMIT 1")) {
                // Read the statement's own diagnostic. Releasing earlier statements resets connection errno.
                if (in_array($stmt->errno,[1054,1146],true)) continue;
                throw new RuntimeException('Cannot verify ownership for '.$table.'.'.$column.' ('.$stmt->errno.').');
            }
            $stmt->bind_param('iss',$owner,$source,$short);
            if (!$stmt->execute()) throw new RuntimeException('Cannot verify document ownership.');
            if ($stmt->get_result()->num_rows) return true;
        }
        return false;
    }
    // Run after commit. Only opaque private files can be removed.
    public static function purgeDetached(mysqli $conn,int $owner,?string $source=null): void {
        $ws=self::workspace();
        $stmt=$conn->prepare('SELECT source_path,relative_path FROM private_documents WHERE workspace_slug=? AND renter_id=? AND (? IS NULL OR source_path=?)');
        $stmt->bind_param('siss',$ws,$owner,$source,$source);
        $stmt->execute();
        foreach ($stmt->get_result() as $row) {
            if (self::attached($conn,$owner,$row['source_path'])) continue;
            $relative=$row['relative_path'];
            try {
                $file=self::physical($relative);
                if (!unlink($file)) throw new RuntimeException('Could not remove detached file.');
            } catch (InvalidArgumentException $missing) {
                // An earlier attempt may already have removed the file.
            }
            $delete=$conn->prepare('DELETE FROM private_documents WHERE workspace_slug=? AND renter_id=? AND relative_path=?');
            $delete->bind_param('sis',$ws,$owner,$relative);
            $delete->execute();
        }
    }
    public static function serveDocument(mysqli $conn,bool $download=false,bool $adminOnly=false): void {
        header('Cache-Control: private, no-store, no-cache, must-revalidate, max-age=0');
        header('Pragma: no-cache'); header('Expires: 0');
        header('X-Content-Type-Options: nosniff'); header('X-Frame-Options: DENY');
        $actor=null; $owner=0; $path='[unsigned]';
        try {
            $actor=self::actor($conn);
            $token=$_GET['t'] ?? '';
            if (!is_string($token) || !preg_match('/^([A-Za-z0-9_-]{1,1024})\.([A-Za-z0-9_-]{43})$/D',$token,$m) ||
                !hash_equals(self::b64(hash_hmac('sha256',$m[1],self::key(),true)),$m[2])) throw new InvalidArgumentException();
            $p=json_decode(base64_decode(strtr($m[1],'-_','+/'),true),true);
            if (!is_array($p) || ($p['ws'] ?? null)!==self::workspace() || !is_int($p['rid'] ?? null) ||
                $p['rid']<1 || $p['rid']>4294967295 || !is_string($p['path'] ?? null)) throw new InvalidArgumentException();
            $owner=$p['rid'];
            // Bound the audit field even for a malformed, correctly signed local grant.
            $path=substr(preg_replace('/[^A-Za-z0-9._\/-]/','?', $p['path']),0,255);
            if (!self::validPath($p['path'])) throw new InvalidArgumentException();
            if (!$actor || ($adminOnly && $actor[1]!=='admin') || ($p['aid'] ?? null)!==$actor[0] || ($p['role'] ?? null)!==$actor[1] ||
                ($actor[1]==='renter' && $owner!==$actor[0]) || !is_int($p['exp'] ?? null) || $p['exp']<time() || $p['exp']>time()+60) throw new InvalidArgumentException();
            $ws=self::workspace();
            $stmt=$conn->prepare('SELECT d.source_path FROM private_documents d JOIN users u ON u.id=d.renter_id WHERE workspace_slug=? AND renter_id=? AND relative_path=?');
            $stmt->bind_param('sis',$ws,$owner,$path);
            $stmt->execute();
            $doc=$stmt->get_result()->fetch_row();
            if (!$doc || !self::attached($conn,$owner,$doc[0])) throw new InvalidArgumentException();
            $file=self::physical($path);
            $mime=(new finfo(FILEINFO_MIME_TYPE))->file($file);
            if (!isset(self::TYPES[$mime])) throw new InvalidArgumentException();
            $stream=fopen($file,'rb');
            if (!$stream) throw new RuntimeException();
            $attachment=$download || $mime==='application/pdf';
            self::audit($conn,$actor,$owner,$path,$attachment?'DOWNLOAD':'VIEW');
            header('Content-Type: '.$mime);
            header('Content-Disposition: '.($attachment?'attachment':'inline').'; filename="'.basename($path).'"');
            header('Content-Length: '.fstat($stream)['size']);
            if (session_status()===PHP_SESSION_ACTIVE) session_write_close();
            fpassthru($stream); fclose($stream);
        } catch (Throwable $e) {
            if (!$e instanceof InvalidArgumentException) error_log('Document service: '.$e->getMessage());
            try { self::audit($conn,$actor,$owner,$path,'DENIED'); } catch (Throwable $log) { error_log('Document denial audit unavailable.'); }
            http_response_code($e instanceof InvalidArgumentException ? 403 : 503);
        }
    }
    public static function register(mysqli $conn,int $owner,string $relative,string $source,string $digest,?array $actor): void {
        $stmt=$conn->prepare('INSERT INTO private_documents(workspace_slug,renter_id,relative_path,source_path,sha256) SELECT ?,id,?,?,? FROM users WHERE id=?');
        $ws=self::workspace();
        $stmt->bind_param('ssssi',$ws,$relative,$source,$digest,$owner);
        if (!$stmt->execute() || $stmt->affected_rows!==1) throw new RuntimeException('Unable to register document.');
        if ($actor) self::audit($conn,$actor,$owner,$relative,'UPLOAD');
    }
    public static function upload(mysqli $conn,int $owner,string $category,array $file,bool $allowPdf=true,int $maxMb=5): string {
        if (($file['error'] ?? null)!==UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name']) ||
            filesize($file['tmp_name'])>$maxMb*1048576) throw new InvalidArgumentException('Invalid upload size or file.');
        return self::save($conn,$owner,$category,$file['tmp_name'],$allowPdf);
    }
    public static function profileBytes(mysqli $conn,int $owner,string $bytes): string {
        if (strlen($bytes)>5*1048576) throw new InvalidArgumentException('Image exceeds 5 MB.');
        $tmp=tmpfile();
        if (!$tmp || fwrite($tmp,$bytes)!==strlen($bytes)) throw new RuntimeException('Temporary image storage unavailable.');
        try { return self::save($conn,$owner,'profiles',stream_get_meta_data($tmp)['uri'],false); }
        finally { fclose($tmp); }
    }
    private static function validatePdf(string $file): void {
        $bytes = file_get_contents($file);
        if ($bytes === false || !preg_match('/^%PDF-[12]\.[0-9](?:\r\n|\r|\n)/', $bytes) ||
            !preg_match('/(?:\r|\n)%%EOF[\x00\x09\x0A\x0C\x0D\x20]*\z/', $bytes)) {
            throw new InvalidArgumentException('Invalid PDF structure.');
        }

        // Decode escaped PDF names. Refuse object streams or encryption that can conceal actions.
        if (preg_match_all('~/[^\x00\x09\x0A\x0C\x0D\x20()<>{}\[\]/%]+~', $bytes, $names)) {
            $blocked = ['/JavaScript','/JS','/OpenAction','/AA','/Launch','/RichMedia','/EmbeddedFile','/XFA','/ObjStm','/Encrypt'];
            foreach ($names[0] as $name) {
                $name = preg_replace_callback('/#([0-9a-f]{2})/i', static fn($part) => chr(hexdec($part[1])), $name);
                if (in_array($name, $blocked, true)) throw new InvalidArgumentException('PDF contains unsupported active or opaque content.');
            }
        }
    }

    public static function save(mysqli $conn,int $owner,string $category,string $tmp,bool $allowPdf,bool $thumbnail=false): string {
        $actor=self::actor($conn);
        if (!$actor || ($actor[1]==='renter' && $owner!==$actor[0])) throw new InvalidArgumentException('Access denied.');
        $mime=(new finfo(FILEINFO_MIME_TYPE))->file($tmp);
        if (!isset(self::TYPES[$mime]) || (!$allowPdf && $mime==='application/pdf')) throw new InvalidArgumentException('Invalid file format.');
        $image=$mime!=='application/pdf';
        $name=bin2hex(random_bytes(16)).'.'.($image?'png':'pdf');
        $relative=$category.'/'.$name;
        $physical=self::directory($category,true).DIRECTORY_SEPARATOR.$name;
        try {
            if ($image) {
                $info=@getimagesize($tmp);
                if (!$info || $info[0]*$info[1]>16777216 || max($info[0],$info[1])>8192 ||
                    ($category==='profiles' && ($info[0]*$info[1]>4194304 || max($info[0],$info[1])>4096))) throw new InvalidArgumentException('Image dimensions exceed limit.');
                $im=@imagecreatefromstring(file_get_contents($tmp));
                if (!$im) throw new InvalidArgumentException('Invalid image encoding.');
                if ($thumbnail && imagesx($im)>300) {
                    $im=imagescale($im,300,-1,IMG_BILINEAR_FIXED);
                    if (!$im) throw new RuntimeException('Cannot resize meter image.');
                }
                imagesavealpha($im,true);
                if (!imagepng($im,$physical)) throw new RuntimeException('Cannot write image.');
            } else {
                self::validatePdf($tmp);
                if (!copy($tmp,$physical)) throw new RuntimeException('Cannot save document.');
            }
            if (!chmod($physical,0600)) throw new RuntimeException('Private document permissions unavailable.');
            $source='uploads/'.$relative;
            accounting_atomic($conn,fn()=>self::register($conn,$owner,$relative,$source,hash_file('sha256',$physical),$actor));
            // Outside the main transaction, failed form updates must not leave accessible files.
            register_shutdown_function(static function () use ($conn,$owner,$source,$relative,$physical) {
                try {
                    if (self::attached($conn,$owner,$source)) return;
                    $ws=self::workspace();
                    $stmt=$conn->prepare('DELETE FROM private_documents WHERE workspace_slug=? AND renter_id=? AND relative_path=?');
                    $stmt->bind_param('sis',$ws,$owner,$relative);
                    if ($stmt->execute() && is_file($physical)) unlink($physical);
                } catch (Throwable $failure) { error_log('Private document cleanup needs reconciliation.'); }
            });
            return $source;
        } catch (Throwable $e) {
            if (is_file($physical)) unlink($physical);
            throw $e;
        }
    }
}
function document_link(?string $path,int $owner=0,string $category='documents',string $endpoint='view_document.php'): string {
    global $conn;
    if (!$path) return '';
    if ($path==='assets/img/default-avatar.png') return '../'.$path;
    $url=SecureDocumentAccess::url($conn,$path,$owner,$category,$endpoint);
    return $url!=='' ? '../'.$url : '';
}

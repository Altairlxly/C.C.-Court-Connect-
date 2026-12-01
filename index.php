<?php
require_once __DIR__ . '/../config.php';
if (session_status() !== PHP_SESSION_ACTIVE) session_start();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function reply(array $data, int $status = 200): void
{
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function error_reply(string $message, int $status = 400): void
{
    reply(['ok' => false, 'error' => $message], $status);
}

function connection(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        $dsn = 'sqlsrv:Server=' . DB_SERVER . ';Database=' . DB_NAME . ';Encrypt=true;TrustServerCertificate=true';
        $username = DB_USER !== '' ? DB_USER : null;
        $password = DB_USER !== '' ? DB_PASS : null;
        $pdo = new PDO($dsn, $username, $password, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
    }
    return $pdo;
}

function body(): array
{
    $data = json_decode(file_get_contents('php://input'), true);
    return is_array($data) ? $data : [];
}

function current_user(): ?array
{
    return $_SESSION['user'] ?? null;
}

function signed_in(?string $role = null): array
{
    $who = current_user();
    if (!$who) error_reply('Please sign in first.', 401);
    if ($role && $who['role'] !== $role) error_reply('This action is not available to your account.', 403);
    return $who;
}

function verify_csrf(array $data): void
{
    $sent = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($data['csrf'] ?? '');
    if (!is_string($sent) || empty($_SESSION['csrf']) || !hash_equals($_SESSION['csrf'], $sent)) {
        error_reply('Your session expired. Refresh the page and try again.', 419);
    }
}

function make_csrf(): string
{
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
    return $_SESSION['csrf'];
}

function manager_venue(PDO $pdo, int $managerId): ?array
{
    $stmt = $pdo->prepare('SELECT TOP (1) * FROM dbo.CC_Venues WHERE ManagerID=? ORDER BY VenueID');
    $stmt->execute([$managerId]);
    return $stmt->fetch() ?: null;
}

function owned_court(PDO $pdo, int $courtId, int $managerId): ?array
{
    $stmt = $pdo->prepare('SELECT c.* FROM dbo.CC_Courts c JOIN dbo.CC_Venues v ON v.VenueID=c.VenueID WHERE c.CourtID=? AND v.ManagerID=?');
    $stmt->execute([$courtId,$managerId]);
    return $stmt->fetch() ?: null;
}

function conflicts(PDO $pdo, int $courtId, string $start, string $end, int $ignoreSession = 0): bool
{
    $stmt=$pdo->prepare("SELECT TOP (1) BookingID FROM dbo.CC_Bookings WHERE CourtID=? AND Status=N'confirmed' AND StartsAt<? AND EndsAt>?");
    $stmt->execute([$courtId,$end,$start]);
    if ($stmt->fetch()) return true;
    $stmt=$pdo->prepare('SELECT TOP (1) BlockID FROM dbo.CC_BlockedTimes WHERE CourtID=? AND StartsAt<? AND EndsAt>?');
    $stmt->execute([$courtId,$end,$start]);
    if ($stmt->fetch()) return true;
    $stmt=$pdo->prepare("SELECT TOP (1) SessionID FROM dbo.CC_OpenPlaySessions WHERE CourtID=? AND Status=N'open' AND StartsAt<? AND EndsAt>? AND SessionID<>?");
    $stmt->execute([$courtId,$end,$start,$ignoreSession]);
    return (bool)$stmt->fetch();
}

function image_reference($value): ?string
{
    $value=trim((string)$value);
    if($value==='') return null;
    if(preg_match('#^https?://[^\s]+$#i',$value)) return $value;
    if(preg_match('#^assets/[A-Za-z0-9._/-]+$#',$value) && strpos($value,'..')===false) return $value;
    error_reply('Use an http/https image link or a file path beginning with assets/.');
}

function make_reference(string $prefix): string
{
    return $prefix . '-' . strtoupper(bin2hex(random_bytes(4)));
}

function manager_data(PDO $pdo, int $managerId): array
{
    $venue=manager_venue($pdo,$managerId);
    if (!$venue) return ['venue'=>null,'courts'=>[],'sessions'=>[],'blocks'=>[],'rentals'=>[]];
    $stmt=$pdo->prepare('SELECT * FROM dbo.CC_Courts WHERE VenueID=? ORDER BY CourtName');
    $stmt->execute([$venue['VenueID']]); $courts=$stmt->fetchAll();
    $stmt=$pdo->prepare("SELECT s.*,c.CourtName,c.Sport,COALESCE(SUM(CASE WHEN p.Status=N'joined' THEN p.Slots ELSE 0 END),0) AS JoinedCount FROM dbo.CC_OpenPlaySessions s JOIN dbo.CC_Courts c ON c.CourtID=s.CourtID LEFT JOIN dbo.CC_OpenPlayParticipants p ON p.SessionID=s.SessionID WHERE c.VenueID=? AND s.Status=N'open' GROUP BY s.SessionID,s.CourtID,s.Title,s.Description,s.StartsAt,s.EndsAt,s.PricePerPlayer,s.MaxPlayers,s.Status,s.CreatedAt,c.CourtName,c.Sport ORDER BY s.StartsAt");
    $stmt->execute([$venue['VenueID']]); $sessions=$stmt->fetchAll();
    foreach ($sessions as &$session) {
        $roster=$pdo->prepare("SELECT u.FullName AS name,p.Slots AS slots FROM dbo.CC_OpenPlayParticipants p JOIN dbo.CC_Users u ON u.UserID=p.PlayerID WHERE p.SessionID=? AND p.Status=N'joined' ORDER BY p.JoinedAt");
        $roster->execute([$session['SessionID']]); $session['roster']=$roster->fetchAll();
    }
    unset($session);
    $stmt=$pdo->prepare('SELECT b.*,c.CourtName FROM dbo.CC_BlockedTimes b JOIN dbo.CC_Courts c ON c.CourtID=b.CourtID WHERE c.VenueID=? AND b.EndsAt>? ORDER BY b.StartsAt');
    $stmt->execute([$venue['VenueID'],date('Y-m-d H:i:s')]); $blocks=$stmt->fetchAll();
    $stmt=$pdo->prepare('SELECT b.*,c.CourtName,c.Sport,u.FullName AS PlayerName,u.Email AS PlayerEmail FROM dbo.CC_Bookings b JOIN dbo.CC_Courts c ON c.CourtID=b.CourtID JOIN dbo.CC_Users u ON u.UserID=b.PlayerID WHERE c.VenueID=? ORDER BY b.StartsAt DESC OFFSET 0 ROWS FETCH NEXT 40 ROWS ONLY');
    $stmt->execute([$venue['VenueID']]); $rentals=$stmt->fetchAll();
    return ['venue'=>$venue,'courts'=>$courts,'sessions'=>$sessions,'blocks'=>$blocks,'rentals'=>$rentals];
}

$action = $_GET['action'] ?? '';
$pdo = null;
try {
    $pdo = connection();
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        if ($action === 'init') {
            reply(['ok'=>true,'csrf'=>make_csrf(),'user'=>current_user(),'bootstrap'=>'5.3.9']);
        }
        if ($action === 'venues') {
            $search=trim($_GET['q']??''); $city=trim($_GET['city']??''); $sport=trim($_GET['sport']??'');
            $sql='SELECT v.VenueID AS venue_id,v.VenueName AS venue_name,v.Address AS address,v.City AS city,v.Description AS description,v.ImageURL AS image_url,c.CourtID AS court_id,c.CourtName AS court_name,c.Sport AS sport,c.Surface AS surface,c.HourlyRate AS hourly_rate FROM dbo.CC_Venues v JOIN dbo.CC_Courts c ON c.VenueID=v.VenueID WHERE c.IsActive=1';
            $params=[];
            if ($search!=='') { $sql.=' AND (v.VenueName LIKE ? OR c.CourtName LIKE ? OR c.Sport LIKE ?)'; array_push($params,"%$search%","%$search%","%$search%"); }
            if ($city!=='') { $sql.=' AND v.City LIKE ?'; $params[]="%$city%"; }
            if ($sport!=='') { $sql.=' AND c.Sport=?'; $params[]=$sport; }
            $sql.=' ORDER BY v.City,v.VenueName,c.CourtName';
            $stmt=$pdo->prepare($sql); $stmt->execute($params);
            $sports=$pdo->query('SELECT DISTINCT Sport FROM dbo.CC_Courts WHERE IsActive=1 ORDER BY Sport')->fetchAll(PDO::FETCH_COLUMN);
            reply(['ok'=>true,'courts'=>$stmt->fetchAll(),'sports'=>$sports]);
        }
        if ($action === 'court') {
            $courtId=(int)($_GET['id']??0); $date=$_GET['date']??date('Y-m-d');
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/',$date)) error_reply('Choose a valid date.');
            $stmt=$pdo->prepare('SELECT c.*,v.VenueName,v.Address,v.City,v.Description AS VenueDescription,v.ImageURL FROM dbo.CC_Courts c JOIN dbo.CC_Venues v ON v.VenueID=c.VenueID WHERE c.CourtID=? AND c.IsActive=1');
            $stmt->execute([$courtId]); $court=$stmt->fetch();
            if (!$court) error_reply('Court not found.',404);
            $slots=[];
            for ($hour=7;$hour<22;$hour++) {
                $start=$date.' '.sprintf('%02d:00:00',$hour); $end=$date.' '.sprintf('%02d:00:00',$hour+1);
                if (strtotime($start)>time() && !conflicts($pdo,$courtId,$start,$end)) $slots[]=sprintf('%02d:00',$hour);
            }
            reply(['ok'=>true,'court'=>$court,'date'=>$date,'slots'=>$slots]);
        }
        if ($action === 'open-play') {
            $date=$_GET['date']??''; $city=trim($_GET['city']??''); $sport=trim($_GET['sport']??'');
            $sql="SELECT s.*,c.CourtName,c.Sport,v.VenueName,v.City,COALESCE((SELECT SUM(p.Slots) FROM dbo.CC_OpenPlayParticipants p WHERE p.SessionID=s.SessionID AND p.Status=N'joined'),0) AS joined_count FROM dbo.CC_OpenPlaySessions s JOIN dbo.CC_Courts c ON c.CourtID=s.CourtID JOIN dbo.CC_Venues v ON v.VenueID=c.VenueID WHERE s.Status=N'open' AND s.StartsAt>?";
            $params=[date('Y-m-d H:i:s')];
            if ($date && preg_match('/^\d{4}-\d{2}-\d{2}$/',$date)) { $sql.=' AND CAST(s.StartsAt AS date)=?'; $params[]=$date; }
            if ($city!=='') { $sql.=' AND v.City LIKE ?'; $params[]="%$city%"; }
            if ($sport!=='') { $sql.=' AND c.Sport=?'; $params[]=$sport; }
            $sql.=' ORDER BY s.StartsAt'; $stmt=$pdo->prepare($sql); $stmt->execute($params); $sessions=$stmt->fetchAll();
            foreach ($sessions as &$session) {
                $roster=$pdo->prepare("SELECT u.FullName AS name,p.Slots AS slots,p.PlayerID FROM dbo.CC_OpenPlayParticipants p JOIN dbo.CC_Users u ON u.UserID=p.PlayerID WHERE p.SessionID=? AND p.Status=N'joined' ORDER BY p.JoinedAt");
                $roster->execute([$session['SessionID']]); $session['roster']=$roster->fetchAll();
            }
            unset($session);
            $sports=$pdo->query('SELECT DISTINCT Sport FROM dbo.CC_Courts WHERE IsActive=1 ORDER BY Sport')->fetchAll(PDO::FETCH_COLUMN);
            reply(['ok'=>true,'sessions'=>$sessions,'sports'=>$sports,'user'=>current_user()]);
        }
        if ($action === 'dashboard') {
            $who=signed_in();
            if ($who['role']==='manager') reply(['ok'=>true,'role'=>'manager','data'=>manager_data($pdo,(int)$who['id'])]);
            $stmt=$pdo->prepare("SELECT b.*,c.CourtName,c.Sport,v.VenueName,v.City FROM dbo.CC_Bookings b JOIN dbo.CC_Courts c ON c.CourtID=b.CourtID JOIN dbo.CC_Venues v ON v.VenueID=c.VenueID WHERE b.PlayerID=? AND b.StartsAt>=? AND b.Status=N'confirmed' ORDER BY b.StartsAt");
            $stmt->execute([$who['id'],date('Y-m-d H:i:s')]); $upcomingBookings=$stmt->fetchAll();
            $stmt=$pdo->prepare("SELECT b.*,c.CourtName,c.Sport,v.VenueName,v.City FROM dbo.CC_Bookings b JOIN dbo.CC_Courts c ON c.CourtID=b.CourtID JOIN dbo.CC_Venues v ON v.VenueID=c.VenueID WHERE b.PlayerID=? AND (b.StartsAt<? OR b.Status<>N'confirmed') ORDER BY b.StartsAt DESC OFFSET 0 ROWS FETCH NEXT 30 ROWS ONLY");
            $stmt->execute([$who['id'],date('Y-m-d H:i:s')]); $pastBookings=$stmt->fetchAll();
            $stmt=$pdo->prepare("SELECT p.*,s.Title,s.StartsAt,s.EndsAt,s.Status AS SessionStatus,s.PricePerPlayer,c.CourtName,c.Sport,v.VenueName,v.City FROM dbo.CC_OpenPlayParticipants p JOIN dbo.CC_OpenPlaySessions s ON s.SessionID=p.SessionID JOIN dbo.CC_Courts c ON c.CourtID=s.CourtID JOIN dbo.CC_Venues v ON v.VenueID=c.VenueID WHERE p.PlayerID=? AND s.StartsAt>=? AND p.Status=N'joined' AND s.Status=N'open' ORDER BY s.StartsAt");
            $stmt->execute([$who['id'],date('Y-m-d H:i:s')]); $upcomingGames=$stmt->fetchAll();
            $stmt=$pdo->prepare("SELECT p.*,s.Title,s.StartsAt,s.EndsAt,s.Status AS SessionStatus,s.PricePerPlayer,c.CourtName,c.Sport,v.VenueName,v.City FROM dbo.CC_OpenPlayParticipants p JOIN dbo.CC_OpenPlaySessions s ON s.SessionID=p.SessionID JOIN dbo.CC_Courts c ON c.CourtID=s.CourtID JOIN dbo.CC_Venues v ON v.VenueID=c.VenueID WHERE p.PlayerID=? AND (s.StartsAt<? OR p.Status<>N'joined' OR s.Status<>N'open') ORDER BY s.StartsAt DESC OFFSET 0 ROWS FETCH NEXT 30 ROWS ONLY");
            $stmt->execute([$who['id'],date('Y-m-d H:i:s')]); $pastGames=$stmt->fetchAll();
            $stmt=$pdo->prepare('SELECT UserID,FullName,Email,Role,AvatarURL,PreferredSports,SkillLevel FROM dbo.CC_Users WHERE UserID=?'); $stmt->execute([$who['id']]);
            reply(['ok'=>true,'role'=>'player','profile'=>$stmt->fetch(),'upcomingBookings'=>$upcomingBookings,'pastBookings'=>$pastBookings,'upcomingGames'=>$upcomingGames,'pastGames'=>$pastGames]);
        }
        error_reply('Unknown request.',404);
    }

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') error_reply('Use GET or POST.',405);
    $data=body(); verify_csrf($data); $action=$data['action']??'';

    if ($action==='register') {
        $name=trim($data['name']??''); $email=strtolower(trim($data['email']??'')); $password=$data['password']??'';
        $role=($data['role']??'')==='manager'?'manager':'player';
        if ($name==='' || !filter_var($email,FILTER_VALIDATE_EMAIL) || strlen($password)<8) error_reply('Enter your name, a valid email, and a password with at least 8 characters.');
        try {
            $stmt=$pdo->prepare('INSERT INTO dbo.CC_Users (FullName,Email,PasswordHash,Role) OUTPUT INSERTED.UserID VALUES (?,?,?,?)');
            $stmt->execute([$name,$email,password_hash($password,PASSWORD_DEFAULT),$role]);
            session_regenerate_id(true); $_SESSION['user']=['id'=>(int)$stmt->fetchColumn(),'name'=>$name,'email'=>$email,'role'=>$role]; make_csrf();
            reply(['ok'=>true,'user'=>current_user(),'message'=>'Your account is ready.']);
        } catch (PDOException $exception) { if (str_contains($exception->getMessage(),'UQ_Users_Email')) error_reply('That email is already registered.'); throw $exception; }
    }

    if ($action==='login') {
        $stmt=$pdo->prepare('SELECT UserID,FullName,Email,PasswordHash,Role FROM dbo.CC_Users WHERE Email=?');
        $stmt->execute([strtolower(trim($data['email']??''))]); $account=$stmt->fetch();
        if (!$account || !password_verify($data['password']??'',$account['PasswordHash'])) error_reply('The email or password did not match.',401);
        session_regenerate_id(true); $_SESSION['user']=['id'=>(int)$account['UserID'],'name'=>$account['FullName'],'email'=>$account['Email'],'role'=>$account['Role']]; make_csrf();
        reply(['ok'=>true,'user'=>current_user(),'message'=>'Signed in.']);
    }
    if ($action==='logout') { signed_in(); $_SESSION=[]; session_regenerate_id(true); make_csrf(); reply(['ok'=>true,'user'=>null]); }

    if ($action==='profile') {
        $who=signed_in('player');
        $skill=in_array($data['skill_level']??'', ['beginner','intermediate','advanced','any'],true)?$data['skill_level']:'any';
        $stmt=$pdo->prepare('UPDATE dbo.CC_Users SET FullName=?,AvatarURL=?,PreferredSports=?,SkillLevel=? WHERE UserID=?');
        $stmt->execute([trim($data['name']??$who['name']),trim($data['avatar_url']??'')?:null,trim($data['preferred_sports']??'')?:null,$skill,$who['id']]);
        $_SESSION['user']['name']=trim($data['name']??$who['name']); reply(['ok'=>true,'message'=>'Profile updated.']);
    }

    if ($action==='book') {
        $who=signed_in('player'); $courtId=(int)($data['court_id']??0); $hours=max(1,min(4,(int)($data['hours']??1)));
        $stamp=strtotime(($data['date']??'').' '.($data['time']??''));
        if (!$stamp || $stamp<=time()) error_reply('Choose a future date and time.');
        $start=date('Y-m-d H:i:s',$stamp); $end=date('Y-m-d H:i:s',$stamp+$hours*3600);
        try {
            $pdo->beginTransaction();
            $lock=$pdo->prepare('SELECT CourtID FROM dbo.CC_Courts WITH (UPDLOCK,HOLDLOCK) WHERE CourtID=? AND IsActive=1'); $lock->execute([$courtId]);
            $court=$pdo->prepare('SELECT c.HourlyRate FROM dbo.CC_Courts c WHERE c.CourtID=? AND c.IsActive=1');$court->execute([$courtId]);$rate=$court->fetchColumn();
            if ($rate===false || conflicts($pdo,$courtId,$start,$end)) { $pdo->rollBack(); error_reply('That time is no longer available.'); }
            $ref=make_reference('CC');
            $stmt=$pdo->prepare("INSERT dbo.CC_Bookings (ReferenceCode,PlayerID,CourtID,StartsAt,EndsAt,TotalAmount,Status) VALUES (?,?,?,?,?,?,N'confirmed')");
            $stmt->execute([$ref,$who['id'],$courtId,$start,$end,$hours*(float)$rate]); $pdo->commit();
            reply(['ok'=>true,'message'=>'Court confirmed. Receipt '.$ref.' is in your dashboard.']);
        } catch (Throwable $exception) { if($pdo->inTransaction())$pdo->rollBack(); throw $exception; }
    }

    if ($action==='cancel_booking') {
        $who=signed_in();
        $stmt=$pdo->prepare("UPDATE b SET Status=N'cancelled' FROM dbo.CC_Bookings b JOIN dbo.CC_Courts c ON c.CourtID=b.CourtID JOIN dbo.CC_Venues v ON v.VenueID=c.VenueID WHERE b.BookingID=? AND b.StartsAt>? AND b.Status=N'confirmed' AND (b.PlayerID=? OR v.ManagerID=?)");
        $stmt->execute([(int)($data['booking_id']??0),date('Y-m-d H:i:s'),$who['id'],$who['id']]);
        reply(['ok'=>true,'message'=>$stmt->rowCount()?'Booking cancelled.':'This booking can no longer be cancelled.']);
    }

    if ($action==='join_openplay') {
        $who=signed_in('player'); $sessionId=(int)($data['session_id']??0); $slots=max(1,min(4,(int)($data['slots']??1)));
        try {
            $pdo->beginTransaction();
            $stmt=$pdo->prepare('SELECT SessionID,StartsAt,MaxPlayers,PricePerPlayer,Status FROM dbo.CC_OpenPlaySessions WITH (UPDLOCK,HOLDLOCK) WHERE SessionID=?');$stmt->execute([$sessionId]);$session=$stmt->fetch();
            $stmt=$pdo->prepare("SELECT COALESCE(SUM(Slots),0) FROM dbo.CC_OpenPlayParticipants WHERE SessionID=? AND Status=N'joined'");$stmt->execute([$sessionId]);$used=(int)$stmt->fetchColumn();
            if (!$session || $session['Status']!=='open' || strtotime($session['StartsAt'])<=time() || $used+$slots>(int)$session['MaxPlayers']) { $pdo->rollBack(); error_reply('Those open-play spots are no longer available.'); }
            $stmt=$pdo->prepare("SELECT ParticipantID FROM dbo.CC_OpenPlayParticipants WHERE SessionID=? AND PlayerID=? AND Status=N'joined'");$stmt->execute([$sessionId,$who['id']]);
            if($stmt->fetch()){$pdo->rollBack();error_reply('You have already joined this game.');}
            $ref=make_reference('OP');$amount=$slots*(float)$session['PricePerPlayer'];
            $stmt=$pdo->prepare("UPDATE dbo.CC_OpenPlayParticipants SET Slots=?,ReferenceCode=?,TotalAmount=?,Status=N'joined',JoinedAt=SYSDATETIME() WHERE SessionID=? AND PlayerID=? AND Status=N'cancelled'");
            $stmt->execute([$slots,$ref,$amount,$sessionId,$who['id']]);
            if(!$stmt->rowCount()){$stmt=$pdo->prepare("INSERT dbo.CC_OpenPlayParticipants (SessionID,PlayerID,Slots,ReferenceCode,TotalAmount,Status) VALUES (?,?,?,?,?,N'joined')");$stmt->execute([$sessionId,$who['id'],$slots,$ref,$amount]);}
            $pdo->commit();reply(['ok'=>true,'message'=>'You are on the roster. Confirmation '.$ref.' is saved to your dashboard.']);
        } catch(Throwable $exception){if($pdo->inTransaction())$pdo->rollBack();throw $exception;}
    }
    if ($action==='leave_openplay') {
        $who=signed_in('player');$stmt=$pdo->prepare("UPDATE dbo.CC_OpenPlayParticipants SET Status=N'cancelled' WHERE SessionID=? AND PlayerID=? AND Status=N'joined'");$stmt->execute([(int)($data['session_id']??0),$who['id']]);
        reply(['ok'=>true,'message'=>$stmt->rowCount()?'You left the open play.':'You were not on this roster.']);
    }

    if ($action==='create_venue') {
        $who=signed_in('manager');if(manager_venue($pdo,$who['id']))error_reply('Your account already has a venue.');
        $stmt=$pdo->prepare('INSERT dbo.CC_Venues (ManagerID,VenueName,Address,City,Description,ImageURL) VALUES (?,?,?,?,?,?)');$stmt->execute([$who['id'],trim($data['name']??''),trim($data['address']??''),trim($data['city']??''),trim($data['description']??''),image_reference($data['image_url']??'')]);
        reply(['ok'=>true,'message'=>'Venue created. Add courts to start listing times.']);
    }
    if ($action==='update_venue_image') {
        $who=signed_in('manager');$venue=manager_venue($pdo,$who['id']);if(!$venue)error_reply('Create your venue first.');
        $stmt=$pdo->prepare('UPDATE dbo.CC_Venues SET ImageURL=? WHERE VenueID=? AND ManagerID=?');$stmt->execute([image_reference($data['image_url']??''),$venue['VenueID'],$who['id']]);
        reply(['ok'=>true,'message'=>'Venue picture updated.']);
    }
    if ($action==='add_court') {
        $who=signed_in('manager');$venue=manager_venue($pdo,$who['id']);if(!$venue)error_reply('Create your venue first.');
        $stmt=$pdo->prepare('INSERT dbo.CC_Courts (VenueID,CourtName,Sport,Surface,HourlyRate) VALUES (?,?,?,?,?)');$stmt->execute([$venue['VenueID'],trim($data['name']??''),trim($data['sport']??''),trim($data['surface']??'')?:null,max(0,(float)($data['hourly_rate']??0))]);reply(['ok'=>true,'message'=>'Court added.']);
    }
    if ($action==='clear_listings') {
        $who=signed_in('manager');$venue=manager_venue($pdo,$who['id']);if(!$venue)error_reply('Create your venue first.');
        try{$pdo->beginTransaction();
            $stmt=$pdo->prepare("UPDATE s SET Status=N'cancelled' FROM dbo.CC_OpenPlaySessions s JOIN dbo.CC_Courts c ON c.CourtID=s.CourtID WHERE c.VenueID=? AND s.Status=N'open'");$stmt->execute([$venue['VenueID']]);$games=$stmt->rowCount();
            $stmt=$pdo->prepare('UPDATE dbo.CC_Courts SET IsActive=0 WHERE VenueID=? AND IsActive=1');$stmt->execute([$venue['VenueID']]);$courts=$stmt->rowCount();
            $pdo->commit();reply(['ok'=>true,'message'=>"Removed $courts courts from public search and cancelled $games open-play games. Existing bookings and history were kept."]);
        }catch(Throwable $exception){if($pdo->inTransaction())$pdo->rollBack();throw $exception;}
    }
    if ($action==='toggle_court') {
        $who=signed_in('manager');$courtId=(int)($data['court_id']??0);if(!owned_court($pdo,$courtId,$who['id']))error_reply('Court not found.',404);
        $stmt=$pdo->prepare('UPDATE dbo.CC_Courts SET IsActive=CASE WHEN IsActive=1 THEN 0 ELSE 1 END WHERE CourtID=?');$stmt->execute([$courtId]);reply(['ok'=>true,'message'=>'Court listing updated.']);
    }
    if ($action==='save_session') {
        $who=signed_in('manager');$sessionId=(int)($data['session_id']??0);$courtId=(int)($data['court_id']??0);$court=owned_court($pdo,$courtId,$who['id']);
        $start=date('Y-m-d H:i:s',strtotime($data['starts_at']??'')?:0);$end=date('Y-m-d H:i:s',strtotime($data['ends_at']??'')?:0);
        if(!$court||strtotime($start)<=time()||strtotime($end)<=strtotime($start))error_reply('Choose your court and a valid future start and end time.');
        if($sessionId){$owner=$pdo->prepare('SELECT s.SessionID FROM dbo.CC_OpenPlaySessions s JOIN dbo.CC_Courts c ON c.CourtID=s.CourtID JOIN dbo.CC_Venues v ON v.VenueID=c.VenueID WHERE s.SessionID=? AND v.ManagerID=? AND s.Status=N\'open\'');$owner->execute([$sessionId,$who['id']]);if(!$owner->fetch()||conflicts($pdo,$courtId,$start,$end,$sessionId))error_reply('The updated time conflicts with another reservation.');
            $stmt=$pdo->prepare('UPDATE dbo.CC_OpenPlaySessions SET CourtID=?,Title=?,Description=?,StartsAt=?,EndsAt=?,PricePerPlayer=?,MaxPlayers=? WHERE SessionID=?');$stmt->execute([$courtId,trim($data['title']??''),trim($data['description']??'')?:null,$start,$end,max(0,(float)($data['price_per_player']??0)),max(1,(int)($data['max_players']??1)),$sessionId]);reply(['ok'=>true,'message'=>'Open-play details updated.']);}
        if(conflicts($pdo,$courtId,$start,$end))error_reply('That court time overlaps a rental, blockout, or another open play.');
        $stmt=$pdo->prepare('INSERT dbo.CC_OpenPlaySessions (CourtID,Title,Description,StartsAt,EndsAt,PricePerPlayer,MaxPlayers) VALUES (?,?,?,?,?,?,?)');$stmt->execute([$courtId,trim($data['title']??''),trim($data['description']??'')?:null,$start,$end,max(0,(float)($data['price_per_player']??0)),max(1,(int)($data['max_players']??1))]);reply(['ok'=>true,'message'=>'Open play published.']);
    }
    if ($action==='cancel_session') {
        $who=signed_in('manager');$stmt=$pdo->prepare("UPDATE s SET Status=N'cancelled' FROM dbo.CC_OpenPlaySessions s JOIN dbo.CC_Courts c ON c.CourtID=s.CourtID JOIN dbo.CC_Venues v ON v.VenueID=c.VenueID WHERE s.SessionID=? AND v.ManagerID=? AND s.Status=N'open'");$stmt->execute([(int)($data['session_id']??0),$who['id']]);reply(['ok'=>true,'message'=>$stmt->rowCount()?'Open play cancelled.':'That session could not be cancelled.']);
    }
    if ($action==='block_time') {
        $who=signed_in('manager');$courtId=(int)($data['court_id']??0);$start=date('Y-m-d H:i:s',strtotime($data['starts_at']??'')?:0);$end=date('Y-m-d H:i:s',strtotime($data['ends_at']??'')?:0);
        if(!owned_court($pdo,$courtId,$who['id'])||strtotime($start)<=time()||strtotime($end)<=strtotime($start)||conflicts($pdo,$courtId,$start,$end))error_reply('Choose an open future time on one of your courts.');
        $stmt=$pdo->prepare('INSERT dbo.CC_BlockedTimes (CourtID,StartsAt,EndsAt,Reason) VALUES (?,?,?,?)');$stmt->execute([$courtId,$start,$end,trim($data['reason']??'Unavailable')]);reply(['ok'=>true,'message'=>'Unavailable time saved.']);
    }
    if ($action==='delete_block') {
        $who=signed_in('manager');$stmt=$pdo->prepare('DELETE b FROM dbo.CC_BlockedTimes b JOIN dbo.CC_Courts c ON c.CourtID=b.CourtID JOIN dbo.CC_Venues v ON v.VenueID=c.VenueID WHERE b.BlockID=? AND v.ManagerID=?');$stmt->execute([(int)($data['block_id']??0),$who['id']]);reply(['ok'=>true,'message'=>'Blocked time removed.']);
    }
    error_reply('Unknown action.',404);
} catch (Throwable $exception) {
    error_log('CourtConnect API: ' . $exception->getMessage());
    reply(['ok'=>false,'error'=>'The server could not complete that request. Check the PHP/SQL Server connection settings.'],500);
}


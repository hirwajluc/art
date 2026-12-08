<?php
/**
 * WinnerNotification — congratulation emails for the top 8 winners of each category.
 *
 * Ranking:      the same query as the "Approved Winners" page (approved submissions,
 *               jury average of submitted evaluations, ties broken by competition code).
 * Certificates: the existing PDFs, matched by category, place and name. Nothing here
 *               creates or changes a certificate; uploads only copy files in as they are.
 * Sending:      only through send(), which is called once per winner by the admin page
 *               after the admin clicks "Send Emails" (or "Retry" on a failed email).
 *               Nothing in this file runs on a schedule, on page load or on preview.
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../helpers/Mailer.php';

class WinnerNotification {

    const SUBJECT = 'Congratulations - GREATER Art Competition Recognition';

    /**
     * The approved email text, word for word. Only the four [placeholders] are replaced
     * (see renderBody). Do not edit this text.
     */
    const TEMPLATE = <<<'EOT'
Dear [Full Name],

On behalf of the GREATER Project team, congratulations! Your work, "[Art Topic]", has been awarded [1st/2nd/3rd/etc...] place in the [Category] category of the GREATER Art Competition, "The Power of Creativity: Green Energy for Tomorrow".

The competition received multiple entries from across Rwanda. Following an initial review, selected entries were forwarded to the jury, composed of six members, who evaluated each work based on creativity, relevance to the theme, technical quality, and social and emotional impact. Your achievement reflects the power of art to inspire a cleaner, more sustainable energy future.

Please find attached your official Certificate of Recognition.

We will hold the official awarding ceremony soon and will contact you with the date and further details. Please keep an eye on your email and phone in the coming days.

Thank you for sharing your talent and creativity with us. Congratulations once again!

Warm regards,

The GREATER Project Team
EOT;

    const TOP_N            = 8;
    const STALE_MINUTES    = 15;        // a "sending" row older than this was interrupted
    const MAX_CC           = 10;
    const MAX_UPLOAD_BYTES = 20971520;  // 20 MB per certificate

    /**
     * DB category key => label on the admin pages, label in the email (the category
     * name printed on the certificates), and the category code in certificate file names.
     */
    const CATEGORIES = [
        'photography_paint' => ['admin' => 'Photography / Paint', 'email' => 'Photography & Paint', 'cert' => 'CatA'],
        'short_video'       => ['admin' => 'Short Video',         'email' => 'Video',               'cert' => 'CatB'],
    ];

    /** e.g. GREATER_Certificate_CatA_Photography-and-Paint_1st-Place_ISHIMWE_Minani_Faustine.pdf */
    const CERT_PATTERN = '/^GREATER_Certificate_(CatA|CatB)_[A-Za-z0-9-]+_([1-9][0-9]?)(?:st|nd|rd|th)-Place_([A-Za-z0-9_]+)\.pdf$/';

    private $db;
    private $certDir;
    private $schemaReady = false;

    public function __construct($db = null) {
        if ($db instanceof PDO) {
            $this->db = $db;
        } else {
            $database = new Database();
            $this->db = $database->getConnection();
        }
        if (!$this->db) {
            throw new RuntimeException('Database connection failed');
        }
        $this->certDir = self::resolveCertificateDir();
    }

    /**
     * Folder holding the certificate PDFs: admin/certificates by default. A server can
     * point elsewhere with admin/config/winner_emails.local.php (git-ignored):
     *   <?php return ['certificate_dir' => '/path/to/individual_certificates'];
     */
    public static function resolveCertificateDir() {
        $dir   = dirname(__DIR__) . '/certificates';
        $local = dirname(__DIR__) . '/config/winner_emails.local.php';
        if (is_file($local)) {
            $cfg = require $local;
            if (is_array($cfg) && !empty($cfg['certificate_dir'])) {
                $dir = (string)$cfg['certificate_dir'];
            }
        }
        return rtrim($dir, '/\\');
    }

    public function getCertificateDir() {
        return $this->certDir;
    }

    // ── Schema ───────────────────────────────────────────────────────────────

    /** One row per winning submission: the send status and a snapshot of what was sent. */
    public function ensureSchema() {
        if ($this->schemaReady) {
            return;
        }
        $this->db->exec("
            CREATE TABLE IF NOT EXISTS `winner_notifications` (
                `id`                 INT NOT NULL AUTO_INCREMENT,
                `submission_id`      INT NOT NULL,
                `category`           VARCHAR(50)  NOT NULL,
                `place`              TINYINT UNSIGNED NOT NULL,
                `recipient_name`     VARCHAR(255) NOT NULL,
                `recipient_email`    VARCHAR(255) NOT NULL,
                `artwork_title`      VARCHAR(500) NOT NULL,
                `certificate_file`   VARCHAR(255) NOT NULL,
                `certificate_sha256` CHAR(64)     DEFAULT NULL,
                `cc_emails`          TEXT,
                `status`             VARCHAR(20)  NOT NULL DEFAULT 'sending',
                `attempts`           INT NOT NULL DEFAULT 0,
                `last_error`         TEXT,
                `last_attempt_at`    DATETIME DEFAULT NULL,
                `sent_at`            DATETIME DEFAULT NULL,
                `sent_by`            INT DEFAULT NULL,
                `created_at`         TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `updated_at`         TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_winner_submission` (`submission_id`),
                KEY `idx_winner_status` (`status`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
        $this->schemaReady = true;
    }

    // ── Winners ──────────────────────────────────────────────────────────────

    /** Top 8 per category with certificate match, email check and send status. */
    public function getWinners() {
        $this->ensureSchema();
        $certs = $this->scanCertificates();
        $log   = $this->getLog();
        $out   = [];

        foreach (self::CATEGORIES as $catKey => $cat) {
            // Same ranking as the Approved Winners page (admin/index.php, case 'winners').
            $stmt = $this->db->prepare("
                SELECT
                    s.id,
                    s.userCode     AS competition_code,
                    s.userName     AS registered_name,
                    s.userEmail    AS email,
                    s.artworkName  AS artwork_name,
                    s.category,
                    SUM(CASE WHEN je.status = 'submitted' THEN 1 ELSE 0 END)                 AS judges_submitted,
                    ROUND(AVG(CASE WHEN je.status = 'submitted' THEN je.total_score END), 1) AS avg_score
                FROM submissions s
                LEFT JOIN jury_evaluations je ON je.submission_id = s.id
                WHERE s.status = 'approved' AND s.category = ?
                GROUP BY s.id
                ORDER BY avg_score IS NULL ASC, avg_score DESC, s.userCode ASC
                LIMIT " . (int)self::TOP_N
            );
            $stmt->execute([$catKey]);

            $rows = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $i => $r) {
                $rows[] = $this->describeWinner($r, $i + 1, $catKey, $certs, $log);
            }
            $out[$catKey] = ['label' => $cat['admin'], 'email_label' => $cat['email'], 'rows' => $rows];
        }
        return $out;
    }

    /** The current winner entry for a submission, or null if it is not in a top 8. */
    public function findWinner($submissionId) {
        foreach ($this->getWinners() as $cat) {
            foreach ($cat['rows'] as $w) {
                if ($w['submission_id'] === (int)$submissionId) {
                    return $w;
                }
            }
        }
        return null;
    }

    private function describeWinner(array $r, $place, $catKey, array $certs, array $log) {
        $id         = (int)$r['id'];
        $registered = self::cleanText($r['registered_name']);
        $email      = trim((string)$r['email']);
        $cert       = $this->matchCertificate($catKey, $place, $registered, $certs);

        $w = [
            'submission_id'    => $id,
            'competition_code' => (string)$r['competition_code'],
            'category'         => $catKey,
            'category_label'   => self::CATEGORIES[$catKey]['email'],
            'place'            => $place,
            'place_label'      => self::ordinal($place),
            'registered_name'  => $registered,
            // The name as printed on the certificate (the official spelling), so the
            // greeting matches the attached certificate.
            'full_name'        => $cert['status'] === 'ok' ? $cert['name'] : $registered,
            'email'            => $email,
            'email_valid'      => self::isValidEmail($email),
            'artwork_name'     => (string)$r['artwork_name'],
            'art_topic'        => self::cleanTitle($r['artwork_name']),
            'avg_score'        => $r['avg_score'],
            'judges_submitted' => (int)$r['judges_submitted'],
            'certificate'      => $cert,
        ];

        $issues = [];
        if ($r['avg_score'] === null) {
            $issues[] = 'Not scored by the jury yet';
        }
        if (!$w['email_valid']) {
            $issues[] = $email === '' ? 'No email address on the submission' : 'Email address is not valid';
        }
        if ($w['art_topic'] === '') {
            $issues[] = 'Artwork title is empty';
        }
        if ($cert['status'] !== 'ok') {
            $issues[] = $cert['message'];
        }
        $w['issues'] = $issues;

        // Send status
        $row = isset($log[$id]) ? $log[$id] : null;
        if (!$row) {
            $status = 'not_sent';
        } elseif ($row['status'] === 'sent') {
            $status = 'sent';
        } elseif ($row['status'] === 'failed') {
            $status = 'failed';
        } elseif ((int)$row['minutes_since_attempt'] >= self::STALE_MINUTES) {
            $status = 'interrupted';
        } else {
            $status = 'sending';
        }
        $w['status']    = $status;
        $w['log']       = $row;
        $w['ready']     = empty($issues) && $status === 'not_sent';
        $w['retryable'] = empty($issues) && in_array($status, ['failed', 'interrupted'], true);
        $w['notes']     = [];
        if ($row && $status === 'sent' && (int)$row['place'] !== $place) {
            $w['notes'][] = 'Sent as ' . self::ordinal((int)$row['place']) . ' place; the ranking now shows ' . self::ordinal($place) . '.';
        }
        return $w;
    }

    /** Send-status rows keyed by submission id. */
    private function getLog() {
        $stmt = $this->db->query("
            SELECT wn.*, TIMESTAMPDIFF(MINUTE, wn.last_attempt_at, NOW()) AS minutes_since_attempt,
                   au.full_name AS sent_by_name
            FROM winner_notifications wn
            LEFT JOIN admin_users au ON au.id = wn.sent_by
        ");
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $out[(int)$row['submission_id']] = $row;
        }
        return $out;
    }

    private function getLogRow($submissionId) {
        $log = $this->getLog();
        return isset($log[(int)$submissionId]) ? $log[(int)$submissionId] : null;
    }

    // ── Certificates ─────────────────────────────────────────────────────────

    /** [categoryKey][place] => list of ['file' => ..., 'name' => ...] found in the certificate folder. */
    public function scanCertificates() {
        $found = [];
        if (!is_dir($this->certDir)) {
            return $found;
        }
        $codes = [];
        foreach (self::CATEGORIES as $key => $c) {
            $codes[$c['cert']] = $key;
        }
        foreach (scandir($this->certDir) as $f) {
            if (!preg_match(self::CERT_PATTERN, $f, $m)) {
                continue;
            }
            $found[$codes[$m[1]]][(int)$m[2]][] = ['file' => $f, 'name' => str_replace('_', ' ', $m[3])];
        }
        return $found;
    }

    /** Number of certificate files in the folder that follow the naming pattern. */
    public function countCertificateFiles() {
        $n = 0;
        foreach ($this->scanCertificates() as $places) {
            foreach ($places as $list) {
                $n += count($list);
            }
        }
        return $n;
    }

    /**
     * The certificate for (category, place) must also carry the winner's name, so a
     * certificate is never sent to the wrong person if the ranking or a file changes.
     */
    private function matchCertificate($catKey, $place, $registeredName, array $certs) {
        $key     = self::nameKey($registeredName);
        $atPlace = isset($certs[$catKey][$place]) ? $certs[$catKey][$place] : [];
        $same    = [];
        foreach ($atPlace as $c) {
            if (self::nameKey($c['name']) === $key) {
                $same[] = $c;
            }
        }

        if (count($same) === 1) {
            $path = $this->certDir . '/' . $same[0]['file'];
            $fh   = @fopen($path, 'rb');
            $head = $fh ? fread($fh, 5) : '';
            if ($fh) {
                fclose($fh);
            }
            if ($head !== '%PDF-') {
                return ['status' => 'unreadable', 'file' => $same[0]['file'], 'name' => $same[0]['name'],
                        'message' => 'Certificate file cannot be read as a PDF'];
            }
            return ['status' => 'ok', 'file' => $same[0]['file'], 'name' => $same[0]['name'],
                    'size' => filesize($path), 'message' => ''];
        }
        if (count($same) > 1) {
            return ['status' => 'ambiguous', 'file' => null, 'name' => null,
                    'message' => 'More than one certificate for this place and name'];
        }
        if ($atPlace) {
            $names = array_map(function ($c) { return $c['name']; }, $atPlace);
            return ['status' => 'name_mismatch', 'file' => null, 'name' => null,
                    'message' => 'The ' . self::ordinal($place) . ' place certificate is for ' . implode(' / ', $names) . ', not this winner'];
        }
        foreach (isset($certs[$catKey]) ? $certs[$catKey] : [] as $otherPlace => $list) {
            foreach ($list as $c) {
                if (self::nameKey($c['name']) === $key) {
                    return ['status' => 'missing', 'file' => null, 'name' => null,
                            'message' => 'Certificate found for ' . self::ordinal($otherPlace) . ' place, but the ranking shows ' . self::ordinal($place)];
                }
            }
        }
        return ['status' => 'missing', 'file' => null, 'name' => null, 'message' => 'No certificate found'];
    }

    /** Absolute path of the matched certificate for a winner, or null. */
    public function certificatePath(array $winner) {
        if ($winner['certificate']['status'] !== 'ok') {
            return null;
        }
        return $this->certDir . '/' . $winner['certificate']['file'];
    }

    /**
     * Copy uploaded certificate PDFs into the certificate folder, unchanged.
     * @param array $files    $_FILES['certificates'] (multiple)
     * @param bool  $replace  overwrite a file of the same name
     */
    public function storeUploads(array $files, $replace, $adminId) {
        $results = [];
        if (!isset($files['name']) || !is_array($files['name'])) {
            return [['file' => '', 'ok' => false, 'message' => 'No files received']];
        }
        if (!$this->ensureCertificateDir()) {
            return [['file' => '', 'ok' => false, 'message' => 'The certificate folder could not be created or is not writable']];
        }

        foreach ($files['name'] as $i => $origName) {
            $name = basename((string)$origName);
            $res  = ['file' => $name, 'ok' => false, 'message' => ''];
            $err  = isset($files['error'][$i]) ? (int)$files['error'][$i] : UPLOAD_ERR_NO_FILE;
            $tmp  = isset($files['tmp_name'][$i]) ? $files['tmp_name'][$i] : '';
            $size = isset($files['size'][$i]) ? (int)$files['size'][$i] : 0;

            if ($err !== UPLOAD_ERR_OK) {
                $res['message'] = $err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE
                    ? 'File is larger than the server allows' : 'Upload failed (code ' . $err . ')';
            } elseif (!preg_match(self::CERT_PATTERN, $name)) {
                $res['message'] = 'Name does not follow GREATER_Certificate_CatA|CatB_…_Nth-Place_Name.pdf';
            } elseif ($size <= 0 || $size > self::MAX_UPLOAD_BYTES) {
                $res['message'] = 'File size must be between 1 byte and 20 MB';
            } elseif (!is_uploaded_file($tmp)) {
                $res['message'] = 'Not a valid upload';
            } elseif (file_get_contents($tmp, false, null, 0, 5) !== '%PDF-') {
                $res['message'] = 'Not a PDF file';
            } elseif (file_exists($this->certDir . '/' . $name) && !$replace) {
                $res['message'] = 'Already there (tick "Replace files with the same name" to overwrite)';
            } elseif (!move_uploaded_file($tmp, $this->certDir . '/' . $name)) {
                $res['message'] = 'Could not save the file';
            } else {
                @chmod($this->certDir . '/' . $name, 0644);
                $res['ok']      = true;
                $res['message'] = 'Saved';
                $this->logActivity($adminId, 'WINNER_CERTIFICATE_UPLOADED', 'Uploaded certificate ' . $name);
            }
            $results[] = $res;
        }
        return $results;
    }

    /** Create the certificate folder (with a deny-all .htaccess) if it is missing. */
    private function ensureCertificateDir() {
        if (!is_dir($this->certDir) && !@mkdir($this->certDir, 0755, true)) {
            return false;
        }
        $ht = $this->certDir . '/.htaccess';
        if (!file_exists($ht)) {
            @file_put_contents($ht, "# Certificates are served only through the admin panel.\n<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n    Order allow,deny\n    Deny from all\n</IfModule>\n");
        }
        if (!file_exists($this->certDir . '/index.html')) {
            @file_put_contents($this->certDir . '/index.html', '');
        }
        return is_writable($this->certDir);
    }

    // ── Message ──────────────────────────────────────────────────────────────

    /** The email text: the approved template with only its four placeholders replaced. */
    public static function renderBody(array $w) {
        return strtr(self::TEMPLATE, [
            '[Full Name]'           => $w['full_name'],
            '[Art Topic]'           => $w['art_topic'],
            '[1st/2nd/3rd/etc...]'  => $w['place_label'],
            '[Category]'            => $w['category_label'],
        ]);
    }

    /** The same words as HTML paragraphs (for mail apps that prefer HTML). No text is added. */
    public static function textToHtml($text) {
        $paragraphs = preg_split("/\n{2,}/", str_replace("\r\n", "\n", $text));
        $html = '';
        foreach ($paragraphs as $p) {
            $html .= '<p style="margin:0 0 14px 0;">' . nl2br(htmlspecialchars($p, ENT_QUOTES, 'UTF-8'), false) . "</p>\n";
        }
        return "<!DOCTYPE html>\n<html>\n<head>\n<meta charset=\"UTF-8\">\n</head>\n"
             . "<body style=\"font-family:Arial,Helvetica,sans-serif;font-size:15px;line-height:1.55;color:#222222;\">\n"
             . $html . "</body>\n</html>\n";
    }

    /** Everything the admin needs to check before sending. Sends nothing. */
    public function preview($submissionId, $ccRaw) {
        $w = $this->findWinner($submissionId);
        if (!$w) {
            return ['success' => false, 'message' => 'This submission is not in the current top 8.'];
        }
        list($cc, $ccErrors) = self::parseCcList($ccRaw);
        $mailer = new Mailer();
        return [
            'success'     => true,
            'winner'      => self::publicWinner($w),
            'from'        => $mailer->getFromHeader(),
            'reply_to'    => $mailer->getReplyTo(),
            'to'          => $w['email'],
            'cc'          => $cc,
            'cc_errors'   => $ccErrors,
            'subject'     => self::SUBJECT,
            'body'        => self::renderBody($w),
            'attachment'  => $w['certificate']['status'] === 'ok'
                ? ['file' => $w['certificate']['file'], 'size' => $w['certificate']['size']]
                : null,
            'issues'      => $w['issues'],
        ];
    }

    // ── Sending ──────────────────────────────────────────────────────────────

    /**
     * Send the congratulation email to one winner. Called only from the admin page's
     * "Send Emails" / "Retry" actions.
     *
     * @param array $expect  what the admin reviewed: place, email, certificate_file.
     *                       Sending stops if any of them changed since the page loaded.
     * @param bool  $retry   true only when the admin chose Retry on a failed or
     *                       interrupted email. A sent email is never sent again.
     */
    public function send($submissionId, $ccRaw, $retry, array $expect, $adminId) {
        $this->ensureSchema();

        list($cc, $ccErrors) = self::parseCcList($ccRaw);
        if ($ccErrors) {
            return self::fail('Invalid CC address: ' . implode(', ', $ccErrors), 'invalid_cc');
        }

        $w = $this->findWinner($submissionId);
        if (!$w) {
            return self::fail('This submission is not in the current top 8.', 'not_winner');
        }
        if ($w['issues']) {
            return self::fail(implode('; ', $w['issues']), 'not_ready', $w);
        }
        $current = ['place' => (string)$w['place'], 'email' => $w['email'], 'certificate_file' => (string)$w['certificate']['file']];
        foreach ($current as $k => $v) {
            if (!isset($expect[$k]) || (string)$expect[$k] !== $v) {
                return self::fail('The winner details changed since this page was loaded. Reload the page and review again.', 'stale_page', $w);
            }
        }

        $path   = $this->certificatePath($w);
        $sha    = hash_file('sha256', $path);
        $ccText = implode(', ', $cc);
        $snap   = [$w['category'], $w['place'], $w['full_name'], $w['email'], $w['art_topic'],
                   $w['certificate']['file'], $sha, $ccText, (int)$adminId];

        // Claim the winner before sending: the unique key on submission_id means two
        // clicks, two tabs or two admins can never both send the same email.
        $claimed = false;
        try {
            $ins = $this->db->prepare("
                INSERT INTO winner_notifications
                    (category, place, recipient_name, recipient_email, artwork_title, certificate_file,
                     certificate_sha256, cc_emails, sent_by, submission_id, status, attempts, last_attempt_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'sending', 1, NOW())
            ");
            $ins->execute(array_merge($snap, [$w['submission_id']]));
            $claimed = true;
        } catch (PDOException $e) {
            if (!isset($e->errorInfo[1]) || (int)$e->errorInfo[1] !== 1062) {   // 1062 = duplicate key
                throw $e;
            }
        }

        if (!$claimed && $retry) {
            $upd = $this->db->prepare("
                UPDATE winner_notifications
                SET category = ?, place = ?, recipient_name = ?, recipient_email = ?, artwork_title = ?,
                    certificate_file = ?, certificate_sha256 = ?, cc_emails = ?, sent_by = ?,
                    status = 'sending', attempts = attempts + 1, last_attempt_at = NOW(), last_error = NULL
                WHERE submission_id = ?
                  AND (status = 'failed'
                       OR (status = 'sending' AND last_attempt_at < NOW() - INTERVAL " . (int)self::STALE_MINUTES . " MINUTE))
            ");
            $upd->execute(array_merge($snap, [$w['submission_id']]));
            $claimed = $upd->rowCount() === 1;
        }

        if (!$claimed) {
            $row = $this->getLogRow($w['submission_id']);
            $st  = $row ? $row['status'] : '';
            if ($st === 'sent') {
                return self::fail('Already sent on ' . $row['sent_at'] . '. It will not be sent again.', 'already_sent', $w);
            }
            if ($st === 'failed' || ($st === 'sending' && (int)$row['minutes_since_attempt'] >= self::STALE_MINUTES)) {
                return self::fail('An earlier attempt did not complete. Use Retry to send it again.', 'needs_retry', $w);
            }
            return self::fail('This email is being sent right now.', 'in_progress', $w);
        }

        $body   = self::renderBody($w);
        $mailer = new Mailer();
        try {
            $result = $mailer->sendWithAttachment($w['email'], self::SUBJECT, $body, self::textToHtml($body),
                                                  $cc, $path, $w['certificate']['file']);
        } catch (Throwable $e) {
            $result = 'Error: ' . $e->getMessage();
        }

        $ok = ($result === true);
        if ($ok) {
            $this->db->prepare("UPDATE winner_notifications SET status = 'sent', sent_at = NOW(), last_error = NULL WHERE submission_id = ?")
                     ->execute([$w['submission_id']]);
        } else {
            $this->db->prepare("UPDATE winner_notifications SET status = 'failed', last_error = ? WHERE submission_id = ?")
                     ->execute([(string)$result, $w['submission_id']]);
        }

        $this->logActivity($adminId, $ok ? 'WINNER_EMAIL_SENT' : 'WINNER_EMAIL_FAILED', sprintf(
            '%s congratulation email: %s place %s, submission %d, to %s%s%s',
            $retry ? 'Retried' : 'Sent', $w['place_label'], $w['category_label'], $w['submission_id'], $w['email'],
            $ccText !== '' ? ', cc ' . $ccText : '',
            $ok ? '' : ' (failed: ' . $result . ')'
        ));

        $fresh = $this->findWinner($w['submission_id']);
        return [
            'success' => $ok,
            'code'    => $ok ? 'sent' : 'send_failed',
            'message' => $ok ? 'Sent to ' . $w['email'] : (string)$result,
            'winner'  => self::publicWinner($fresh ?: $w),
        ];
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    /** Fields the admin page needs for one winner (no file paths). */
    public static function publicWinner(array $w) {
        $log = $w['log'];
        return [
            'submission_id'    => $w['submission_id'],
            'place'            => $w['place'],
            'place_label'      => $w['place_label'],
            'category'         => $w['category'],
            'full_name'        => $w['full_name'],
            'email'            => $w['email'],
            'certificate_file' => $w['certificate']['file'],
            'status'           => $w['status'],
            'ready'            => $w['ready'],
            'retryable'        => $w['retryable'],
            'issues'           => $w['issues'],
            'notes'            => $w['notes'],
            'attempts'         => $log ? (int)$log['attempts'] : 0,
            'sent_at'          => $log ? $log['sent_at'] : null,
            'last_attempt_at'  => $log ? $log['last_attempt_at'] : null,
            'last_error'       => $log ? $log['last_error'] : null,
            'cc_emails'        => $log ? $log['cc_emails'] : null,
            'sent_by_name'     => $log ? $log['sent_by_name'] : null,
        ];
    }

    private static function fail($message, $code, $w = null) {
        return ['success' => false, 'code' => $code, 'message' => $message, 'winner' => $w ? self::publicWinner($w) : null];
    }

    /**
     * Split a CC list (comma, semicolon, space or new line) into valid unique addresses.
     * @return array [string[] $valid, string[] $invalid]
     */
    public static function parseCcList($raw) {
        $items = is_array($raw) ? $raw : preg_split('/[\s,;]+/', (string)$raw, -1, PREG_SPLIT_NO_EMPTY);
        $valid = [];
        $invalid = [];
        $seen = [];
        foreach ($items as $item) {
            $addr = trim((string)$item);
            if ($addr === '') {
                continue;
            }
            if (!self::isValidEmail($addr)) {
                $invalid[] = $addr;
                continue;
            }
            $k = strtolower($addr);
            if (!isset($seen[$k])) {
                $seen[$k] = true;
                $valid[]  = $addr;
            }
        }
        if (count($valid) > self::MAX_CC) {
            $invalid[] = 'more than ' . self::MAX_CC . ' CC addresses';
        }
        return [$valid, $invalid];
    }

    public static function isValidEmail($email) {
        return $email !== '' && !preg_match('/[\r\n,;<>"]/', $email)
            && filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
    }

    public static function ordinal($n) {
        $n = (int)$n;
        if ($n % 100 >= 11 && $n % 100 <= 13) {
            return $n . 'th';
        }
        switch ($n % 10) {
            case 1:  return $n . 'st';
            case 2:  return $n . 'nd';
            case 3:  return $n . 'rd';
            default: return $n . 'th';
        }
    }

    /** Trim and collapse runs of spaces. */
    public static function cleanText($s) {
        $t = preg_replace('/\s+/u', ' ', (string)$s);
        return trim($t === null ? (string)$s : $t);
    }

    /** The stored title, without one pair of wrapping quotes (the template already quotes it). */
    public static function cleanTitle($title) {
        $t = self::cleanText($title);
        if (preg_match('/^["\'\x{201C}\x{201D}\x{2018}\x{2019}](.+)["\'\x{201C}\x{201D}\x{2018}\x{2019}]$/u', $t, $m)) {
            $t = trim($m[1]);
        }
        return $t;
    }

    /** Case-, order- and punctuation-insensitive key for comparing names. */
    public static function nameKey($name) {
        $s = (string)$name;
        if (function_exists('iconv')) {
            $t = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s);
            if ($t !== false) {
                $s = $t;
            }
        }
        $parts = preg_split('/[^a-z0-9]+/', strtolower($s), -1, PREG_SPLIT_NO_EMPTY);
        sort($parts);
        return implode(' ', $parts);
    }

    private function logActivity($adminId, $action, $description) {
        try {
            $stmt = $this->db->prepare("INSERT INTO admin_activity_logs (user_id, action, description, ip_address) VALUES (?, ?, ?, ?)");
            $stmt->execute([(int)$adminId, $action, $description, isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : null]);
        } catch (Exception $e) {
            error_log('WinnerNotification::logActivity — ' . $e->getMessage());
        }
    }
}

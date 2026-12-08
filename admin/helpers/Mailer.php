<?php
class Mailer {

    private $fromEmail = 'no_reply@greaterproject.eu';
    private $fromName  = 'GREATER Art Competition';
    private $replyTo   = 'info@greaterproject.eu';

    /** @return bool|string true, or an error message */
    public function send(string $toEmail, string $toName, string $subject, string $htmlBody) {
        $headers  = "MIME-Version: 1.0\r\n";
        $headers .= "Content-Type: text/html; charset=UTF-8\r\n";
        $headers .= "From: {$this->fromName} <{$this->fromEmail}>\r\n";
        $headers .= "Reply-To: info@greaterproject.eu\r\n";
        $headers .= "X-Mailer: PHP/" . phpversion() . "\r\n";

        $ok = @mail($toEmail, $subject, $htmlBody, $headers);
        return $ok ? true : 'mail() returned false — check server mail configuration';
    }

    public function getFromHeader(): string {
        return "{$this->fromName} <{$this->fromEmail}>";
    }

    public function getReplyTo(): string {
        return $this->replyTo;
    }

    /**
     * Send a plain-text message with an HTML alternative and one attached file,
     * through PHP mail() like send() above.
     *
     * @param string[] $cc            addresses for the Cc header
     * @param array    $inlineImages  images the HTML shows with src="cid:…":
     *                                [['cid' => ..., 'path' => ..., 'type' => 'image/png', 'name' => ...], ...]
     * @return bool|string  true, or an error message
     */
    public function sendWithAttachment(string $toEmail, string $subject, string $textBody, string $htmlBody,
                                       array $cc, string $attachmentPath, string $attachmentName,
                                       string $attachmentType = 'application/pdf', array $inlineImages = []) {
        foreach (array_merge([$toEmail], $cc) as $addr) {
            if (preg_match('/[\r\n,;<>"]/', $addr) || !filter_var($addr, FILTER_VALIDATE_EMAIL)) {
                return 'Invalid email address: ' . $addr;
            }
        }
        if (preg_match('/[\r\n]/', $subject)) {
            return 'Invalid subject';
        }
        $data = @file_get_contents($attachmentPath);
        if ($data === false || $data === '') {
            return 'Could not read the attachment ' . basename($attachmentPath);
        }
        $attachmentName = preg_replace('/[^A-Za-z0-9._-]/', '_', $attachmentName);
        $images = [];
        foreach ($inlineImages as $img) {
            $bytes = @file_get_contents($img['path']);
            if ($bytes === false || $bytes === '' || !preg_match('/^[A-Za-z0-9.@_-]+$/', $img['cid'])) {
                return 'Could not read the inline image ' . basename($img['path']);
            }
            $images[] = ['cid' => $img['cid'], 'type' => $img['type'], 'data' => $bytes,
                         'name' => preg_replace('/[^A-Za-z0-9._-]/', '_', $img['name'])];
        }

        $eol   = "\r\n";
        $mixed = '=_mixed_' . bin2hex(random_bytes(12));
        $alt   = '=_alt_' . bin2hex(random_bytes(12));
        $rel   = '=_rel_' . bin2hex(random_bytes(12));

        $headers  = 'MIME-Version: 1.0' . $eol;
        $headers .= "From: {$this->fromName} <{$this->fromEmail}>" . $eol;
        $headers .= "Reply-To: {$this->replyTo}" . $eol;
        if ($cc) {
            $headers .= 'Cc: ' . implode(', ', $cc) . $eol;
        }
        $headers .= 'X-Mailer: PHP/' . phpversion() . $eol;
        $headers .= 'Content-Type: multipart/mixed; boundary="' . $mixed . '"';

        $crlf = function ($s) { return preg_replace("/\r\n|\r|\n/", "\r\n", $s); };

        $body  = 'This is a multi-part message in MIME format.' . $eol . $eol;
        $body .= '--' . $mixed . $eol;
        $body .= 'Content-Type: multipart/alternative; boundary="' . $alt . '"' . $eol . $eol;
        $body .= '--' . $alt . $eol;
        $body .= 'Content-Type: text/plain; charset=UTF-8' . $eol;
        $body .= 'Content-Transfer-Encoding: quoted-printable' . $eol . $eol;
        $body .= quoted_printable_encode($crlf($textBody)) . $eol;
        $body .= '--' . $alt . $eol;
        if ($images) {
            $body .= 'Content-Type: multipart/related; boundary="' . $rel . '"' . $eol . $eol;
            $body .= '--' . $rel . $eol;
        }
        $body .= 'Content-Type: text/html; charset=UTF-8' . $eol;
        $body .= 'Content-Transfer-Encoding: quoted-printable' . $eol . $eol;
        $body .= quoted_printable_encode($crlf($htmlBody)) . $eol;
        foreach ($images as $img) {
            $body .= '--' . $rel . $eol;
            $body .= 'Content-Type: ' . $img['type'] . '; name="' . $img['name'] . '"' . $eol;
            $body .= 'Content-Transfer-Encoding: base64' . $eol;
            $body .= 'Content-ID: <' . $img['cid'] . '>' . $eol;
            $body .= 'Content-Disposition: inline; filename="' . $img['name'] . '"' . $eol . $eol;
            $body .= chunk_split(base64_encode($img['data']), 76, $eol);
        }
        if ($images) {
            $body .= '--' . $rel . '--' . $eol;
        }
        $body .= '--' . $alt . '--' . $eol . $eol;
        $body .= '--' . $mixed . $eol;
        $body .= 'Content-Type: ' . $attachmentType . '; name="' . $attachmentName . '"' . $eol;
        $body .= 'Content-Transfer-Encoding: base64' . $eol;
        $body .= 'Content-Disposition: attachment; filename="' . $attachmentName . '"' . $eol . $eol;
        $body .= chunk_split(base64_encode($data), 76, $eol);
        $body .= '--' . $mixed . '--' . $eol;

        error_clear_last();
        $ok = @mail($toEmail, $subject, $body, $headers);
        if ($ok) {
            return true;
        }
        $err = error_get_last();
        return 'mail() returned false — the server did not accept the message'
             . ($err && !empty($err['message']) ? ' (' . $err['message'] . ')' : '');
    }
}

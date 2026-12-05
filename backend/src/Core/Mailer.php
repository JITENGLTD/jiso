<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Outgoing email.
 *
 * Transports: "mail" (PHP mail()), "log" (writes to storage/logs/mail.log -
 * handy on shared hosting where SMTP is unavailable) and "none".
 */
final class Mailer
{
    public static function send(string $to, string $subject, string $htmlBody, ?string $textBody = null): bool
    {
        $transport = strtolower(Config::str('MAIL_TRANSPORT', 'mail'));
        if ($transport === 'none') {
            return false;
        }
        if ($transport === 'log') {
            Logger::info('Mail (log transport)', [
                'to' => $to,
                'subject' => $subject,
                'body' => Str::excerpt(strip_tags($textBody ?? $htmlBody), 2000),
            ]);
            return true;
        }

        $from = Config::str('MAIL_FROM_ADDRESS', 'no-reply@' . Config::str('APP_URL', 'localhost'));
        $fromName = Config::str('MAIL_FROM_NAME', Config::str('APP_NAME', 'App'));
        $headers = [
            'MIME-Version: 1.0',
            'Content-Type: text/html; charset=UTF-8',
            'From: ' . $fromName . ' <' . $from . '>',
            'Reply-To: ' . $from,
            'X-Mailer: PHP/' . PHP_VERSION,
        ];
        $plain = $textBody ?? trim(preg_replace('/\s+/', ' ', strip_tags($htmlBody)) ?? '');
        @mail($to, $subject, $plain, implode("\r\n", $headers));
        return true;
    }

    /** Render a simple, responsive HTML email shell. */
    public static function template(string $title, string $bodyHtml): string
    {
        $appName = htmlspecialchars(Config::str('APP_NAME', 'App'), ENT_QUOTES);
        $year = date('Y');
        return <<<HTML
        <!doctype html>
        <html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
        <title>{$title}</title></head>
        <body style="margin:0;padding:0;background:#f0f2f5;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif">
          <div style="max-width:560px;margin:0 auto;padding:24px 16px">
            <div style="background:#ffffff;border-radius:14px;overflow:hidden;border:1px solid #e6e8eb">
              <div style="padding:20px 24px;border-bottom:1px solid #eceef1;font-weight:700;font-size:17px">{$appName}</div>
              <div style="padding:24px;font-size:15px;line-height:1.6;color:#1f2328">{$bodyHtml}</div>
              <div style="padding:16px 24px;border-top:1px solid #eceef1;font-size:12px;color:#8a9199">
                &copy; {$year} {$appName}. This message was sent automatically.
              </div>
            </div>
          </div>
        </body></html>
        HTML;
    }
}

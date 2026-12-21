<?php
/**
 * ONSLO team invitation email. Table layout and inline styles so it renders in Gmail, Outlook and Apple Mail.
 * Variables: $hostName, $inviteeEmail, $acceptUrl, $expiresOn, $logoUrl, $subject.
 */
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="light">
    <title><?= e($subject) ?></title>
</head>
<body style="margin:0;padding:0;background-color:#f4f5f7;-webkit-text-size-adjust:100%;">
<div style="display:none;max-height:0;overflow:hidden;opacity:0;color:#f4f5f7;"><?= e($hostName) ?> invited you to join their ONSLO AI team. This invitation expires on <?= e($expiresOn) ?>.</div>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color:#f4f5f7;">
    <tr>
        <td align="center" style="padding:32px 16px;">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="max-width:560px;">
                <tr>
                    <td style="padding:0 0 20px 0;">
                        <table role="presentation" cellpadding="0" cellspacing="0" border="0">
                            <tr>
                                <td style="vertical-align:middle;padding-right:10px;">
                                    <img src="<?= e($logoUrl) ?>" width="36" height="36" alt="" style="display:block;border:0;border-radius:8px;">
                                </td>
                                <td style="vertical-align:middle;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;font-size:22px;font-weight:700;letter-spacing:0.5px;color:#17191d;">
                                    ONSLO <span style="color:#246bce;">AI</span>
                                </td>
                            </tr>
                        </table>
                    </td>
                </tr>
                <tr>
                    <td style="background-color:#ffffff;border:1px solid #e1e4e8;border-radius:12px;padding:36px 32px;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;color:#17191d;">
                        <p style="margin:0 0 8px 0;font-size:12px;font-weight:700;letter-spacing:1.2px;text-transform:uppercase;color:#246bce;">Team invitation</p>
                        <h1 style="margin:0 0 16px 0;font-size:24px;line-height:32px;font-weight:700;color:#17191d;">Join <?= e($hostName) ?>’s team</h1>
                        <p style="margin:0 0 16px 0;font-size:15px;line-height:24px;color:#3d424a;">
                            <strong style="color:#17191d;"><?= e($hostName) ?></strong> has invited you to join their workspace on ONSLO AI as a Team Member. Once you accept, you can use the drives, calendars and messages they share with the team.
                        </p>
                        <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin:28px 0;">
                            <tr>
                                <td align="center" bgcolor="#246bce" style="border-radius:8px;">
                                    <a href="<?= e($acceptUrl) ?>" target="_blank" style="display:inline-block;padding:14px 28px;font-size:15px;font-weight:700;color:#ffffff;text-decoration:none;border-radius:8px;background-color:#246bce;">Accept Invitation</a>
                                </td>
                            </tr>
                        </table>
                        <p style="margin:0 0 8px 0;font-size:13px;line-height:20px;color:#686d76;">Or copy this link into your browser:</p>
                        <p style="margin:0 0 24px 0;font-size:13px;line-height:20px;word-break:break-all;">
                            <a href="<?= e($acceptUrl) ?>" target="_blank" style="color:#246bce;text-decoration:underline;"><?= e($acceptUrl) ?></a>
                        </p>
                        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color:#f4f5f7;border-radius:8px;">
                            <tr>
                                <td style="padding:16px 18px;font-size:13px;line-height:20px;color:#3d424a;">
                                    Sign in, or create your free account, with <strong style="color:#17191d;"><?= e($inviteeEmail) ?></strong>. The invitation only works for this email address.<br>
                                    This link works once and expires on <strong style="color:#17191d;"><?= e($expiresOn) ?></strong>.
                                </td>
                            </tr>
                        </table>
                    </td>
                </tr>
                <tr>
                    <td style="padding:20px 8px 0 8px;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;font-size:12px;line-height:18px;color:#9298a2;text-align:center;">
                        If you weren’t expecting this invitation, you can ignore this email. Nothing changes unless you accept it.<br>
                        © ONSLO AI · <a href="https://www.onsloai.com" style="color:#9298a2;text-decoration:underline;">onsloai.com</a>
                    </td>
                </tr>
            </table>
        </td>
    </tr>
</table>
</body>
</html>

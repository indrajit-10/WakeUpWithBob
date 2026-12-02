<?php
/**
 * Admin · Settings  (  /admin/settings.php  )
 * Edit the Events buttons in the left sidebar, the Ask Bob button and its
 * thank-you message, and change the inbox that receives alert emails (new
 * comments / Ask Bob topics / feedback) without editing config or redeploying. The API key and the on/off
 * switch stay in the server's config/env (secrets don't belong in the database);
 * this page shows their current state read-only and lets Bob send a test alert.
 */
require __DIR__ . '/../../app/admin.php';
require __DIR__ . '/../../app/ctas.php';

if (!admin_logged_in()) {
    redirect('/admin/');
}

// Is real sending wired up, or are we in log-to-file mode?
$mailEnabled = defined('MAIL_ENABLED') && MAIL_ENABLED;
$hasKey      = defined('RESEND_API_KEY') && RESEND_API_KEY !== '';
$hasCurl     = function_exists('curl_init');
$mailLive    = $mailEnabled && $hasKey && $hasCurl;

$notice = '';
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();

    if (isset($_POST['save_email'])) {
        $email = clip($_POST['alert_email'] ?? '', 120);
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'That does not look like a valid email address.';
        } else {
            setting_set('alert_email', $email);   // empty clears the override → falls back to ADMIN_EMAIL
            redirect('/admin/settings.php?saved=1');
        }
    } elseif (isset($_POST['save_events']) || isset($_POST['ev_action'])) {
        // Events buttons. The rows come back in the order shown. Move up / down,
        // Delete and Add only change the form (nothing is saved until "Save
        // buttons"), so a slip is undone by leaving the page.
        $rows = [];
        $posted = is_array($_POST['ev'] ?? null) ? $_POST['ev'] : [];
        ksort($posted, SORT_NUMERIC);
        foreach ($posted as $r) {
            if (is_array($r)) {
                $rows[] = [
                    'text' => clip($r['text'] ?? '', 60),
                    'url'  => is_string($r['url'] ?? null) ? trim($r['url']) : '',
                    'icon' => is_string($r['icon'] ?? null) && array_key_exists($r['icon'], event_button_icons()) ? $r['icon'] : '',
                    'on'   => !empty($r['on']),
                ];
            }
        }
        $rows   = array_slice($rows, 0, EVENT_BUTTONS_MAX);
        $action = is_string($_POST['ev_action'] ?? null) ? $_POST['ev_action'] : '';
        if ($action !== '') {
            if ($action === 'add') {
                if (count($rows) < EVENT_BUTTONS_MAX) {
                    $rows[] = ['text' => '', 'url' => '', 'icon' => '', 'on' => true];
                } else {
                    $errors[] = 'There can be at most ' . EVENT_BUTTONS_MAX . ' buttons.';
                }
            } elseif (preg_match('/^(up|down|delete):(\d+)\z/', $action, $m) && isset($rows[(int) $m[2]])) {
                $k = (int) $m[2];
                if ($m[1] === 'delete') {
                    array_splice($rows, $k, 1);
                } else {
                    $to = $m[1] === 'up' ? $k - 1 : $k + 1;
                    if (isset($rows[$to])) {
                        [$rows[$k], $rows[$to]] = [$rows[$to], $rows[$k]];
                    }
                }
            }
            $evForm    = $rows;
            $evUnsaved = true;
        } else {
            // Save. A row with neither text nor link is dropped; otherwise both are
            // needed, and the link must be a full http(s) address.
            $keep = [];
            foreach ($rows as $k => $r) {
                $n = $k + 1;
                if (trim($r['text']) === '' && $r['url'] === '') {
                    continue;
                }
                $url = clean_http_url($r['url']);
                if (trim($r['text']) === '') {
                    $errors[] = "Button {$n}: add the button text (or clear the link to remove the button).";
                }
                if (mb_strlen($r['url']) > 2000) {          // refused rather than cut short: the end may be tracking tags
                    $errors[] = "Button {$n}: that link is too long (2000 characters at most).";
                } elseif ($url === '') {
                    $errors[] = "Button {$n}: the link must be a full web address starting with https://";
                }
                $keep[] = ['text' => trim($r['text']), 'url' => $url, 'icon' => $r['icon'], 'on' => $r['on']];
            }
            if (!$errors) {
                event_buttons_save($keep);
                redirect('/admin/settings.php?events=1');   // no #anchor: the message at the top must stay visible
            }
            $evForm    = $rows;
            $evUnsaved = true;
        }
    } elseif (isset($_POST['save_askbob'])) {
        // The Ask Bob button and the thank-you message on the Ask Bob page.
        $askOn   = !empty($_POST['askbob_on']);
        $askText = clip($_POST['askbob_text'] ?? '', 40);
        $askRaw  = is_string($_POST['askbob_url'] ?? null) ? trim($_POST['askbob_url']) : '';
        $askUrl  = $askRaw === '' ? '/ask-bob.php' : askbob_clean_link($askRaw);
        $thanks  = is_string($_POST['askbob_thanks'] ?? null) ? trim(str_replace(["\r\n", "\r"], "\n", $_POST['askbob_thanks'])) : '';
        if ($askOn && $askText === '') {
            $errors[] = 'Ask Bob: add the button text, or untick “Show the Ask Bob button”.';
        }
        if (mb_strlen($askRaw) > 2000) {
            $errors[] = 'Ask Bob: that link is too long (2000 characters at most).';
        } elseif ($askUrl === '') {
            $errors[] = 'Ask Bob: the link must be a page on this site (like /ask-bob.php) or a full address starting with https://';
        }
        if (mb_strlen($thanks) > 1000) {
            $errors[] = 'Ask Bob: the thank-you message is ' . number_format(mb_strlen($thanks)) . ' characters long; 1,000 at most.';
        }
        if (!$errors) {
            setting_set('askbob_btn_on', $askOn ? '1' : '0');
            setting_set('askbob_btn_text', $askText);
            setting_set('askbob_btn_url', $askUrl);
            setting_set('askbob_thanks', $thanks);
            redirect('/admin/settings.php?askbob=1');
        }
        $askForm = ['on' => $askOn, 'text' => $askText, 'url' => $askRaw, 'thanks' => $thanks];
    } elseif (isset($_POST['send_test'])) {
        $to = alert_recipient();
        if ($to === '') {
            $errors[] = 'Set an alert email (or ADMIN_EMAIL in config) before sending a test.';
        } else {
            $ok = send_admin_alert(
                'Test alert · ' . SITE_NAME,
                '<p>This is a <strong>test alert</strong> from your ' . e(SITE_NAME) . ' admin settings.</p>'
                . '<p>If you received this by email, alerts are working.</p>',
                "This is a test alert from your " . SITE_NAME . " admin settings.\n"
                . "If you received this by email, alerts are working."
            );
            if ($mailLive) {
                redirect($ok ? '/admin/settings.php?test=sent' : '/admin/settings.php?test=failed');
            }
            redirect('/admin/settings.php?test=logged');   // log-mode: written to data/mail.log
        }
    }
}

// Post/Redirect/Get success + test messages
if (!$errors) {
    if (!empty($_GET['saved']))            $notice = 'Saved. New alerts will go to the address below.';
    elseif (!empty($_GET['events']))       $notice = 'Saved. The Events buttons in the left sidebar are updated.';
    elseif (!empty($_GET['askbob']))       $notice = 'Saved. The Ask Bob button and thank-you message are updated.';
    elseif (($_GET['test'] ?? '') === 'sent')   $notice = 'Test alert sent — check the inbox.';
    elseif (($_GET['test'] ?? '') === 'logged') $notice = 'Mail is in log mode, so the test was written to data/mail.log (not emailed).';
    elseif (($_GET['test'] ?? '') === 'failed') $errors[] = 'The test could not be sent. Check the server error log and your Resend key.';
}

// Each form shows what was just typed (if saving failed, or after Move / Delete /
// Add, which don't save), else what is saved.
$evForm    = $evForm ?? event_buttons_all();
$evUnsaved = $evUnsaved ?? false;
$askForm   = $askForm ?? (askbob_button_settings() + ['thanks' => (string) setting_get('askbob_thanks', '')]);

$currentEmail = (string) setting_get('alert_email', '');
$effective    = alert_recipient();
$configEmail  = defined('ADMIN_EMAIL') ? (string) ADMIN_EMAIL : '';
$mailFrom     = defined('MAIL_FROM') ? (string) MAIL_FROM : '';

$pageTitle  = 'Settings · ' . SITE_NAME;
$showSearch = false;
require __DIR__ . '/../../app/views/header.php';
?>
<div class="app admin-app">
  <div class="admin-shell">
    <?php include __DIR__ . '/_sidebar.php'; ?>
    <main class="admin-main">
      <div class="admin-header">
        <div>
          <h1>Settings</h1>
          <p class="muted">The Events buttons, the Ask Bob button, and where email alerts are sent when a reader comments, suggests an Ask Bob topic, or sends feedback.</p>
        </div>
      </div>

      <?php if ($notice !== ''): ?>
        <div class="admin-msg admin-success"><?= e($notice) ?></div>
      <?php endif; ?>
      <?php if ($errors): ?>
        <div class="admin-msg admin-error">
          <ul><?php foreach ($errors as $error): ?><li><?= e($error) ?></li><?php endforeach; ?></ul>
        </div>
      <?php endif; ?>

      <div class="admin-card" id="events-buttons">
        <h2>Events buttons (left sidebar)</h2>
        <p class="muted">The maroon eCard buttons under the menu in the left sidebar (and in the menu on phones), top to bottom in this order. They open in a new tab. Untick “Show” to hide a button without deleting it.</p>
        <?php if ($evUnsaved): ?>
          <div class="admin-msg admin-warn">Not saved yet — press <b>Save buttons</b> to put these changes on the site.</div>
        <?php endif; ?>
        <form class="admin-form" method="post" action="/admin/settings.php">
          <?= csrf_field() ?>
          <?php /* Enter in a box saves (the first submit button in a form is the one Enter presses). */ ?>
          <button class="sr-only" type="submit" name="save_events" value="1" tabindex="-1" aria-hidden="true">Save buttons</button>
          <?php foreach ($evForm as $k => $b): ?>
            <fieldset class="cta-edit">
              <legend>Button <?= (int) $k + 1 ?></legend>
              <label class="cta-show"><input type="checkbox" name="ev[<?= (int) $k ?>][on]" value="1"<?= $b['on'] ? ' checked' : '' ?>> Show this button</label>
              <label>
                <span>Button text</span>
                <input type="text" name="ev[<?= (int) $k ?>][text]" value="<?= e($b['text']) ?>" maxlength="60">
              </label>
              <label>
                <span>Link</span>
                <input type="url" name="ev[<?= (int) $k ?>][url]" value="<?= e($b['url']) ?>" maxlength="2000" placeholder="https://www.123greetings.com/…">
              </label>
              <label>
                <span>Icon</span>
                <select name="ev[<?= (int) $k ?>][icon]">
                  <?php foreach (event_button_icons() as $key => $icon): ?>
                    <option value="<?= e($key) ?>"<?= $key === $b['icon'] ? ' selected' : '' ?>><?= e($icon['label']) ?></option>
                  <?php endforeach; ?>
                </select>
              </label>
              <?php if (trim($b['text']) !== ''): ?>
                <div class="cta-preview"><span class="muted tiny">Preview</span><span class="btn-orange btn-maroon"><?= event_button_icon_svg($b['icon']) ?><?= e(trim($b['text'])) ?></span></div>
              <?php endif; ?>
              <div class="ev-row-actions">
                <button class="pill" type="submit" name="ev_action" value="up:<?= (int) $k ?>" formnovalidate<?= $k === 0 ? ' disabled' : '' ?>>↑ Move up</button>
                <button class="pill" type="submit" name="ev_action" value="down:<?= (int) $k ?>" formnovalidate<?= $k === count($evForm) - 1 ? ' disabled' : '' ?>>↓ Move down</button>
                <button class="pill ev-delete" type="submit" name="ev_action" value="delete:<?= (int) $k ?>" formnovalidate>Delete</button>
              </div>
            </fieldset>
          <?php endforeach; ?>
          <?php if (!$evForm): ?>
            <p class="muted">No Events buttons — the left sidebar shows none. Add one below.</p>
          <?php endif; ?>
          <div class="admin-form-actions">
            <button class="pill" type="submit" name="ev_action" value="add" formnovalidate<?= count($evForm) >= EVENT_BUTTONS_MAX ? ' disabled' : '' ?>>+ Add a button</button>
            <button class="btn-orange" type="submit" name="save_events" value="1">Save buttons</button>
          </div>
        </form>
      </div>

      <div class="admin-card" id="ask-bob">
        <h2>Ask Bob</h2>
        <p class="muted">The “Ask Bob” button at the top of the right sidebar (and of the menu on phones), and the message readers see after sending a topic. The topics arrive in <a href="/admin/ask-bob.php">Ask Bob</a>.</p>
        <form class="admin-form" method="post" action="/admin/settings.php">
          <?= csrf_field() ?>
          <label class="cta-show"><input type="checkbox" name="askbob_on" value="1"<?= $askForm['on'] ? ' checked' : '' ?>> Show the Ask Bob button</label>
          <label>
            <span>Button text</span>
            <input type="text" name="askbob_text" value="<?= e($askForm['text']) ?>" maxlength="40">
          </label>
          <label>
            <span>Link</span>
            <input type="text" name="askbob_url" value="<?= e($askForm['url']) ?>" maxlength="2000" placeholder="/ask-bob.php">
          </label>
          <p class="muted tiny">Leave it as <code>/ask-bob.php</code> for the Ask Bob page, or enter a full address starting with https:// (it then opens in a new tab).</p>
          <label>
            <span>Thank-you message</span>
            <textarea name="askbob_thanks" rows="3" maxlength="1000" placeholder="<?= e(ASKBOB_THANKS_DEFAULT) ?>"><?= e($askForm['thanks']) ?></textarea>
          </label>
          <p class="muted tiny">Shown on the Ask Bob page after a reader sends a topic. Leave it empty to use the standard message shown in the box.</p>
          <div class="admin-form-actions">
            <button class="btn-orange" type="submit" name="save_askbob" value="1">Save</button>
          </div>
        </form>
      </div>

      <div class="admin-card">
        <h2>Alert email</h2>
        <p class="muted">Every new comment, Ask Bob topic, feedback and contact message is emailed here — one email per submission.</p>
        <form class="admin-form" method="post" action="/admin/settings.php">
          <?= csrf_field() ?>
          <label>
            <span>Send alerts to</span>
            <input type="email" name="alert_email" value="<?= e($currentEmail) ?>"
                   placeholder="<?= e($configEmail !== '' ? $configEmail : 'you@yourdomain.com') ?>" maxlength="120">
          </label>
          <p class="muted tiny">
            <?php if ($currentEmail === '' && $configEmail !== ''): ?>
              Leave blank to use the address from your server config (<strong><?= e($configEmail) ?></strong>).
            <?php else: ?>
              Leave blank to fall back to the address in your server config.
            <?php endif; ?>
            Alerts currently go to <strong><?= e($effective !== '' ? $effective : 'nowhere — none set') ?></strong>.
          </p>
          <div class="admin-form-actions">
            <button class="btn-orange" type="submit" name="save_email" value="1">Save</button>
          </div>
        </form>
      </div>

      <div class="admin-card">
        <h2>Sending status</h2>
        <?php if ($mailLive): ?>
          <p class="admin-status-live">● Live — alerts are emailed through Resend.</p>
        <?php else: ?>
          <p class="admin-status-off">● Log mode — alerts are written to <code>data/mail.log</code>, not emailed.</p>
          <p class="muted tiny">
            To send real emails, set these on your server (environment variables, or in
            <code>app/config.php</code>):
            <?php if (!$mailEnabled): ?><code>MAIL_ENABLED=true</code><?php endif; ?>
            <?php if (!$hasKey): ?> <code>RESEND_API_KEY=…</code><?php endif; ?>
            <?php if (!$hasCurl): ?> (PHP <code>curl</code> extension is not available here)<?php endif; ?>.
          </p>
        <?php endif; ?>
        <ul class="admin-kv">
          <li><span>From address</span><strong><?= e($mailFrom !== '' ? $mailFrom : '(not set)') ?></strong></li>
          <li><span>API key</span><strong><?= $hasKey ? 'set ✓' : 'not set' ?></strong></li>
        </ul>
        <form method="post" action="/admin/settings.php">
          <?= csrf_field() ?>
          <button class="pill" type="submit" name="send_test" value="1">Send a test alert</button>
        </form>
        <p class="muted tiny">The API key is a secret and stays in your server config — it is never shown or editable here.</p>
      </div>
    </main>
  </div>
</div>
<?php require __DIR__ . '/../../app/views/footer.php'; ?>

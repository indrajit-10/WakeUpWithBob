<?php
/**
 * Ask Bob  (  /ask-bob.php  )  — a reader suggests a topic for Bob to write about.
 *
 * Reached from the "Ask Bob" button at the top of the right sidebar. Name and
 * email are optional, the topic is required. Each topic is saved to the ask_bob
 * table (Admin → Ask Bob, where Bob marks it Done or Rejected) and emailed to the
 * alert address. After sending, the form is replaced by the thank-you message Bob
 * sets in Admin → Settings → Ask Bob.
 */
require __DIR__ . '/../app/helpers.php';
require __DIR__ . '/../app/db.php';
require_once __DIR__ . '/../app/ctas.php';

ensure_session();

$form   = ['name' => remembered_name(), 'email' => '', 'topic' => ''];
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email = is_string($_POST['email'] ?? null) ? trim($_POST['email']) : '';
    $topic = is_string($_POST['topic'] ?? null) ? trim(str_replace(["\r\n", "\r"], "\n", $_POST['topic'])) : '';
    // Control characters are never part of a name or topic (a line break in the name
    // would also break the alert email's subject line); line breaks in the topic stay.
    $topic = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $topic) ?? '';
    $name  = trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', clip($_POST['name'] ?? '', 80)) ?? '');
    $form  = ['name' => $name, 'email' => mb_substr($email, 0, 300), 'topic' => $topic];

    // At most 5 topics per visitor session in any 10 minutes.
    $now    = time();
    $recent = array_values(array_filter(
        is_array($_SESSION['askbob_times'] ?? null) ? $_SESSION['askbob_times'] : [],
        static fn ($t): bool => is_int($t) && $t > $now - 600
    ));

    $token = $_POST['csrf'] ?? '';
    if (!is_string($token) || empty($_SESSION['csrf']) || !hash_equals($_SESSION['csrf'], $token)) {
        // Not csrf_check(): a page left open for hours gets a friendly "try again"
        // with everything still typed in, instead of the bare error screen.
        $errors[] = 'Sorry, that didn’t go through. Please press “Send to Bob” again.';
    } elseif (clip($_POST['website'] ?? '', 200) !== '') {
        // Honeypot: a box people never see. Bots fill in every field — act as if
        // it worked, so they have no reason to try again, and store nothing.
        $_SESSION['askbob_sent'] = true;
        redirect('/ask-bob.php?sent=1');
    } elseif (count($recent) >= 5) {
        $errors[] = 'Too many tries. Please wait a few minutes and try again.';
    } else {
        if ($topic === '') {
            $errors[] = 'Please tell Bob the topic you would like him to cover.';
        } elseif (mb_strlen($topic) > 2000) {
            $errors[] = 'The topic is ' . number_format(mb_strlen($topic)) . ' characters long. Please keep it to 2,000.';
        }
        if ($email !== '' && (strlen($email) > 254 || filter_var($email, FILTER_VALIDATE_EMAIL) === false)) {
            $errors[] = 'Please enter a valid email address, or leave it empty.';
        }
    }

    if (!$errors) {
        try {
            $pdo->prepare('INSERT INTO ask_bob (name, email, topic) VALUES (?, ?, ?)')
                ->execute([$form['name'], $email, $topic]);
        } catch (PDOException $e) {
            error_log('ask-bob: ' . $e->getMessage());
            $errors[] = 'Sorry, that didn’t go through. Please try again in a moment.';
        }
    }

    if (!$errors) {
        $recent[] = $now;
        $_SESSION['askbob_times'] = $recent;
        remember_name($form['name']);

        $name = $form['name'];
        $link = (defined('SITE_URL') ? SITE_URL : '') . '/admin/ask-bob.php';
        send_admin_alert(
            'New “Ask Bob” topic' . ($name !== '' ? ' from ' . $name : ''),
            '<p>A reader suggested a topic for Bob' . ($name !== '' ? ' — <strong>' . e($name) . '</strong>' : '') . ':</p>'
            . '<blockquote>' . nl2br(e($topic)) . '</blockquote>'
            . ($email !== '' ? '<p>Reply-to: ' . e($email) . '</p>' : '')
            . '<p><a href="' . e($link) . '">Open Ask Bob in the admin →</a></p>',
            'New Ask Bob topic' . ($name !== '' ? " from $name" : '') . ":\n\n$topic\n"
            . ($email !== '' ? "Reply-to: $email\n" : '') . "\nAdmin: $link"
        );

        $_SESSION['askbob_sent'] = true;
        redirect('/ask-bob.php?sent=1');
    }
}

// The thank-you shows once, straight after sending; reloading it later shows the form.
$sent = !empty($_GET['sent']) && !empty($_SESSION['askbob_sent']);
unset($_SESSION['askbob_sent']);

$pageTitle = 'Ask Bob · ' . SITE_NAME;
require __DIR__ . '/../app/views/header.php';
?>
<div class="app">
  <div class="shell">

    <nav class="left">
      <?php include __DIR__ . '/../app/views/leftnav.php'; ?>
    </nav>

    <main class="center">
      <div class="feedhead">
        <b>Ask Bob</b>
      </div>

      <article class="post">
        <?php if ($sent): ?>
          <div class="askbob-thanks" role="status">
            <p class="post-text"><?= e(askbob_thanks()) ?></p>
            <a class="pill" href="/ask-bob.php">Suggest another topic</a>
          </div>
        <?php else: ?>
          <p class="post-text">Is there something you would like Bob to write about? Tell him the topic below — he reads every suggestion.</p>

          <?php if ($errors): ?>
            <div class="askbob-error" role="alert">
              <ul><?php foreach ($errors as $err): ?><li><?= e($err) ?></li><?php endforeach; ?></ul>
            </div>
          <?php endif; ?>

          <form class="contact-form" method="post" action="/ask-bob.php">
            <?= csrf_field() ?>
            <div style="position:absolute; left:-9999px" aria-hidden="true"><input type="text" name="website" tabindex="-1" autocomplete="off"></div>
            <div class="contact-row">
              <label><span>Your name <span class="opt">(optional)</span></span>
                <input type="text" name="name" value="<?= e($form['name']) ?>" maxlength="80" autocomplete="name">
              </label>
              <label><span>Email <span class="opt">(optional, if you’d like a reply)</span></span>
                <input type="email" name="email" value="<?= e($form['email']) ?>" maxlength="254" autocomplete="email">
              </label>
            </div>
            <label><span>Topic you want us to cover</span>
              <textarea name="topic" rows="6" required maxlength="2000" placeholder="What would you like Bob to write about?"><?= e($form['topic']) ?></textarea>
            </label>
            <div class="contact-bar">
              <span class="tiny"><span class="dot"></span>Goes privately to Bob — never posted publicly.</span>
              <button class="btn-orange" type="submit">Send to Bob</button>
            </div>
          </form>
        <?php endif; ?>
      </article>
    </main>

    <aside class="right">
      <?php include __DIR__ . '/../app/views/sidebar.php'; ?>
    </aside>

  </div>
</div>
<?php require __DIR__ . '/../app/views/footer.php'; ?>

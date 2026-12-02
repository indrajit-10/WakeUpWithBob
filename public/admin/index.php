<?php
require __DIR__ . '/../../app/admin.php';

$pageTitle = 'Admin · ' . SITE_NAME;
$showSearch = false;
$notice = '';
$errors = [];
$editQuestion = null;
// What Bob typed, put back into the form when a save is refused, so nothing is lost.
$form = ['title' => '', 'body' => '', 'image_url' => '', 'publish_at' => ''];
$editPublishInput = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();

    if (!empty($_POST['logout'])) {
        admin_logout();
        redirect('/admin/');
    }

    if (!admin_logged_in()) {
        // Reachable before login, so hostile shapes must not crash it.
        $username = clip($_POST['username'] ?? '', 80);
        $password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';

        if ($username === '' || $password === '') {
            $errors[] = 'Please enter both your username and password.';
        } elseif (!admin_login($username, $password)) {
            sleep(1);   // small, deliberate delay to slow password guessing
            $errors[] = 'Those admin credentials were not accepted.';
        } else {
            // Signing in lands on Stats: the first thing you want after logging in
            // is the state of the site, not a blank composer.
            redirect('/admin/stats.php');
        }
    } else {
        if (!empty($_POST['delete_question_id'])) {
            delete_question(post_int('delete_question_id'));
            redirect('/admin/?deleted=1');
        } elseif (!empty($_POST['edit_question_id'])) {
            $id       = post_int('edit_question_id');
            $title    = clip($_POST['title'] ?? '', 200);
            $body     = clip($_POST['body'] ?? '', POST_BODY_MAX * 10);
            $imageUrl = clean_http_url($_POST['image_url'] ?? '');
            $publishAt = local_input_to_utc($_POST['publish_at'] ?? '');
            $errors   = post_form_errors($body, $publishAt);
            $check    = $errors ? ['errors' => [], 'notes' => []] : post_body_check($body);
            $errors   = array_merge($errors, $check['errors']);
            if ($errors) {
                // Show the form again with the changes just typed, not the stored post.
                $editQuestion = get_question($id);
                if ($editQuestion) {
                    $editQuestion['title']     = $title;
                    $editQuestion['body']      = $body;
                    $editQuestion['image_url'] = clip($_POST['image_url'] ?? '', 2000);
                    $editPublishInput          = clip($_POST['publish_at'] ?? '', 40);
                }
            } else {
                // The date field is prefilled to minute precision, so a submit that
                // never touched it would otherwise rewrite created_at and drop the
                // stored seconds — enough to reorder two posts from the same minute
                // and swap their numbers. Only write the date when it really changed.
                $existing = get_question($id);
                if ($existing && $publishAt !== null
                    && utc_to_local_input($existing['created_at']) === utc_to_local_input($publishAt)) {
                    $publishAt = null;   // unchanged — leave created_at exactly as it is
                }
                update_question($id, $title, $body, $imageUrl !== '' ? $imageUrl : null, $publishAt);
                $_SESSION['admin_post_notes'] = $check['notes'];
                redirect('/admin/?updated=1&id=' . $id);
            }
        } else {
            $title    = clip($_POST['title'] ?? '', 200);
            $body     = clip($_POST['body'] ?? '', POST_BODY_MAX * 10);
            $imageUrl = clean_http_url($_POST['image_url'] ?? '');
            $publishAt = local_input_to_utc($_POST['publish_at'] ?? '');
            $errors   = post_form_errors($body, $publishAt);
            $check    = $errors ? ['errors' => [], 'notes' => []] : post_body_check($body);
            $errors   = array_merge($errors, $check['errors']);
            if ($errors) {
                $form = [
                    'title'      => $title,
                    'body'       => $body,
                    'image_url'  => clip($_POST['image_url'] ?? '', 2000),
                    'publish_at' => clip($_POST['publish_at'] ?? '', 40),
                ];
            } else {
                $newId = create_question($title, $body, $imageUrl !== '' ? $imageUrl : null, $publishAt);
                $_SESSION['admin_post_notes'] = $check['notes'];
                // Tell Bob where it actually went: scheduled, straight to the archive
                // (backdated past the 7-day home window), or live on the feed.
                $where = is_scheduled($publishAt) ? 'scheduled'
                    : (($publishAt !== null && db_time($publishAt) < time() - 7 * 86400) ? 'archived' : '1');
                redirect('/admin/?created=' . $where . '&id=' . $newId);
            }
        }
    }
}

/** The checks every save shares: a body, not too long, a readable date. */
function post_form_errors(string $body, ?string $publishAt): array {
    if ($body === '') {
        return ['Please write the post itself — a title is optional, the text is not.'];
    }
    if (mb_strlen($body) > POST_BODY_MAX) {
        return ['The post is ' . number_format(mb_strlen($body)) . ' characters long; the limit is '
            . number_format(POST_BODY_MAX) . '. Please shorten it — nothing was saved.'];
    }
    if (($_POST['publish_at'] ?? '') !== '' && $publishAt === null) {
        return ['That publish date could not be read — please pick it again.'];
    }
    return [];
}

// Things the HTML cleaner changed in the post just saved (shown once, after the redirect).
$postNotes = [];
if (admin_logged_in() && !empty($_SESSION['admin_post_notes']) && is_array($_SESSION['admin_post_notes'])) {
    $postNotes = $_SESSION['admin_post_notes'];
}
unset($_SESSION['admin_post_notes']);

// which post are we editing? (GET ?edit=)
if (admin_logged_in() && !$editQuestion && !empty($_GET['edit'])) {
    $editQuestion = get_question((int) $_GET['edit']);
}

// success messages after a redirect (Post/Redirect/Get)
if (!$errors) {
    if (($_GET['created'] ?? '') === 'scheduled') $notice = 'Saved — it will publish by itself at the date and time you set.';
    elseif (($_GET['created'] ?? '') === 'archived') $notice = 'Posted and filed straight into the archive — it is older than the 7-day home feed.';
    elseif (!empty($_GET['created'])) $notice = 'Your new morning post is live on the feed.';
    elseif (!empty($_GET['updated'])) $notice = 'Your changes were saved.';
    elseif (!empty($_GET['deleted'])) $notice = 'The post was deleted from the feed.';
}

// The post just saved is scheduled: say when it goes live and link to its preview
// (question.php shows a scheduled post only to a signed-in admin).
$previewId = 0;
$savedId   = is_scalar($_GET['id'] ?? null) ? (int) $_GET['id'] : 0;
if (!$errors && $savedId > 0 && admin_logged_in() && (!empty($_GET['created']) || !empty($_GET['updated']))) {
    $saved = get_question($savedId);
    if ($saved && is_scheduled($saved['created_at'])) {
        $previewId = (int) $saved['id'];
        $notice = (!empty($_GET['updated']) ? 'Your changes were saved. It' : 'Saved. It')
            . ' will publish by itself on ' . fmt_datetime($saved['created_at']) . '.';
    }
}

// paginated history of ALL posts (10 per page) — only when logged in
$perPage = 10;
$page = max(1, (int) ($_GET['page'] ?? 1));
$totalPosts = 0;
$totalPages = 1;
$questions = [];
if (admin_logged_in()) {
    $totalPosts = (int) $pdo->query('SELECT COUNT(*) FROM questions')->fetchColumn();
    $totalPages = max(1, (int) ceil($totalPosts / $perPage));
    $page = min($page, $totalPages);
    $offset = ($page - 1) * $perPage;
    // all_comment_count is the REAL number the delete would take with it: comment_count
    // only tracks approved ones, but questions.id is ON DELETE CASCADE, so pending
    // comments go too. The delete confirmation needs the true figure.
    $stmt = $pdo->prepare(
        'SELECT id, post_number, title, body, created_at, comment_count,
                (SELECT COUNT(*) FROM comments c WHERE c.question_id = questions.id) AS all_comment_count
         FROM questions ORDER BY COALESCE(post_number, id) DESC, id DESC LIMIT ? OFFSET ?'
    );
    $stmt->bindValue(1, $perPage, PDO::PARAM_INT);
    $stmt->bindValue(2, $offset, PDO::PARAM_INT);
    $stmt->execute();
    $questions = $stmt->fetchAll();
}

$extraJs = ['/assets/js/editor.js'];   // composer toolbar (bold / italic / underline + emoji)
require __DIR__ . '/../../app/views/header.php';
?>

<?php if (!admin_logged_in()): ?>

  <!-- Logged out: a plain sign-in screen. No sidebar, no counts, nothing leaked. -->
  <div class="admin-login">
    <div class="admin-card admin-login-card">
      <div class="admin-login-brand"><img src="/assets/img/logo.svg" alt="" width="26" height="26"> Admin sign-in</div>
      <p>Sign in to publish and manage Five minutes with Bob.</p>
      <?php if ($errors): ?>
        <div class="admin-msg admin-error">
          <ul><?php foreach ($errors as $error): ?><li><?= e($error) ?></li><?php endforeach; ?></ul>
        </div>
      <?php endif; ?>
      <form class="admin-form" method="post" action="/admin/">
        <?= csrf_field() ?>
        <label><span>Username</span><input type="text" name="username" value="" autocomplete="username" required></label>
        <label><span>Password</span><input type="password" name="password" autocomplete="current-password" required></label>
        <button class="btn-orange" type="submit">Sign in</button>
      </form>
    </div>
  </div>

<?php else: ?>

  <div class="app admin-app">
    <div class="admin-shell">
      <?php include __DIR__ . '/_sidebar.php'; ?>
      <main class="admin-main">
        <div class="admin-header">
          <div>
            <h1>Admin dashboard</h1>
            <p class="muted">Publish, edit and review every morning post.</p>
          </div>
          <form method="post" action="/admin/">
            <?= csrf_field() ?>
            <input type="hidden" name="logout" value="1">
            <button class="pill" type="submit" style="background:var(--red); color: var(--card);line-height: 1; padding-bottom: 13px;">Log out</button>
          </form>
        </div>

        <?php if ($notice !== ''): ?>
          <div class="admin-msg admin-success"><?= e($notice) ?><?php if ($previewId): ?>
            <a href="/question.php?id=<?= $previewId ?>" target="_blank" rel="noopener" style="margin-left:6px; font-weight:700; text-decoration:underline">Preview it</a><?php endif; ?></div>
        <?php endif; ?>
        <?php if ($postNotes): ?>
          <div class="admin-msg admin-warn">
            <b>Saved — but please check the post:</b>
            <ul><?php foreach ($postNotes as $note): ?><li><?= e($note) ?></li><?php endforeach; ?></ul>
          </div>
        <?php endif; ?>
        <?php if ($errors): ?>
          <div class="admin-msg admin-error">
            <ul><?php foreach ($errors as $error): ?><li><?= e($error) ?></li><?php endforeach; ?></ul>
          </div>
        <?php endif; ?>

        <div class="admin-card" id="compose">
          <?php if ($editQuestion): ?>
            <h2>Edit post #<?= (int) $editQuestion['post_number'] ?></h2>
            <p>Update the question below, then save your changes.</p>
            <form class="admin-form" method="post" action="/admin/">
              <?= csrf_field() ?>
              <input type="hidden" name="edit_question_id" value="<?= (int) $editQuestion['id'] ?>">
              <label><span>Title <span class="opt">(optional)</span></span><input type="text" name="title" value="<?= e($editQuestion['title']) ?>"></label>
              <div class="editor-label">
                <label for="edit-body">Post</label>
                <?php $editorTarget = 'edit-body'; include __DIR__ . '/../../app/views/editor-toolbar.php'; ?>
                <textarea id="edit-body" name="body" rows="12" data-editor-field required><?= e($editQuestion['body']) ?></textarea>
              <p class="editor-help">HTML works too: links, images (each needs alt text), <code>[caption]…[/caption]</code> and the WordPress classes <code>aligncenter</code>, <code>alignleft</code>, <code>alignright</code>. Put each image on its own line, with a blank line above and below. To see a post before it goes public, give it a future publish date, save, then open it from “All posts” below.</p>
              </div>
              <label><span>Image URL (optional)</span><input type="url" name="image_url" value="<?= e($editQuestion['image_url'] ?? '') ?>"></label>
              <label><span>Publish date &amp; time</span>
                <input type="datetime-local" name="publish_at" value="<?= e($editPublishInput ?? utc_to_local_input($editQuestion['created_at'])) ?>">
              </label>
              <p class="muted tiny pub-hint">A past date files it straight into the archive; a future date holds it back until then. Times are <?= e(defined('APP_TIMEZONE') ? APP_TIMEZONE : 'UTC') ?>.</p>
              <div class="admin-form-actions">
                <button class="btn-orange" type="submit">Save changes</button>
                <a class="pill" href="/admin/">Cancel</a>
              </div>
            </form>
          <?php else: ?>
            <h2>Post to the feed</h2>
            <p>Create a new morning question that appears on the public home page.</p>
            <form class="admin-form" method="post" action="/admin/">
              <?= csrf_field() ?>
              <label><span>Title <span class="opt">(optional)</span></span><input type="text" name="title" placeholder="Leave blank to post without a heading" value="<?= e($form['title']) ?>"></label>
              <div class="editor-label">
                <label for="post-body">Post</label>
                <?php $editorTarget = 'post-body'; include __DIR__ . '/../../app/views/editor-toolbar.php'; ?>
                <textarea id="post-body" name="body" rows="12" data-editor-field placeholder="Write this morning's post. Your line breaks are kept exactly as you type them." required><?= e($form['body']) ?></textarea>
              <p class="editor-help">HTML works too: links, images (each needs alt text), <code>[caption]…[/caption]</code> and the WordPress classes <code>aligncenter</code>, <code>alignleft</code>, <code>alignright</code>. Put each image on its own line, with a blank line above and below. To see a post before it goes public, give it a future publish date, save, then open it from “All posts” below.</p>
              </div>
              <label><span>Image URL (optional)</span><input type="url" name="image_url" placeholder="https://example.com/photo.jpg" value="<?= e($form['image_url']) ?>"></label>
              <label><span>Publish date &amp; time <span class="opt">(optional)</span></span>
                <input type="datetime-local" name="publish_at" value="<?= e($form['publish_at']) ?>">
              </label>
              <p class="muted tiny pub-hint">Leave blank to publish now. A <b>past</b> date backdates it into the archive; a <b>future</b> date schedules it — it appears by itself, no cron needed. Times are <?= e(defined('APP_TIMEZONE') ? APP_TIMEZONE : 'UTC') ?>.</p>
              <button class="btn-orange" type="submit">Publish to feed</button>
            </form>
          <?php endif; ?>
        </div>

        <div class="admin-card">
          <div class="admin-card-head">
            <h2>All posts</h2>
            <span class="muted"><?= (int) $totalPosts ?> total · newest first</span>
          </div>
          <?php if ($questions): ?>
            <ul class="post-history">
              <?php foreach ($questions as $q): ?>
                <li>
                  <span class="post-num">#<?= (int) $q['post_number'] ?></span>
                  <div class="post-hist-main">
                    <a class="post-hist-title" href="/question.php?id=<?= (int) $q['id'] ?>" target="_blank"><?= e(post_label($q['title'], $q['body'], $q['post_number'] ?? null)) ?></a>
                    <div class="post-hist-meta">
                      <?= e(fmt_datetime($q['created_at'])) ?> · <?= (int) $q['comment_count'] ?> comments
                      <?php if (is_scheduled($q['created_at'])): ?>
                        <span class="badge-sched">Scheduled</span>
                      <?php endif; ?>
                    </div>
                  </div>
                  <div class="post-hist-actions">
                    <a class="pill" href="/admin/?edit=<?= (int) $q['id'] ?>#compose">Edit</a>
                    <?php if (is_scheduled($q['created_at'])): /* not public yet: only a signed-in admin can open it */ ?>
                      <a class="pill" href="/question.php?id=<?= (int) $q['id'] ?>" target="_blank" rel="noopener">Preview</a>
                    <?php endif; ?>
                    <?php
                      /* Deleting a post is a hard DELETE with no undo, and questions.id is
                         ON DELETE CASCADE, so every comment on it goes too -- approved and
                         pending alike. "Delete post #55?" hid that; the message now names
                         the post and says how much goes with it. */
                      $delLabel = post_label($q['title'], $q['body'], $q['post_number'] ?? null);
                      $delKids  = (int) ($q['all_comment_count'] ?? 0);
                      $delMsg   = 'Are you sure? Post #' . (int) $q['post_number'] . ' "' . $delLabel . '"'
                        . ($delKids > 0
                            ? ($delKids === 1 ? ' and the 1 comment on it' : ' and all ' . $delKids . ' comments on it')
                            : '')
                        . ' will be deleted permanently. This cannot be undone.';
                    ?>
                    <form method="post" action="/admin/" data-confirm="<?= e($delMsg) ?>">
                      <?= csrf_field() ?>
                      <input type="hidden" name="delete_question_id" value="<?= (int) $q['id'] ?>">
                      <button class="admin-delete" type="submit">Delete</button>
                    </form>
                  </div>
                </li>
              <?php endforeach; ?>
            </ul>

            <?php if ($totalPages > 1): ?>
              <nav class="pagination">
                <a class="page-link<?= $page <= 1 ? ' disabled' : '' ?>" href="/admin/?page=<?= max(1, $page - 1) ?>">← Prev</a>
                <span class="page-info">Page <?= (int) $page ?> of <?= (int) $totalPages ?></span>
                <a class="page-link<?= $page >= $totalPages ? ' disabled' : '' ?>" href="/admin/?page=<?= min($totalPages, $page + 1) ?>">Next →</a>
              </nav>
            <?php endif; ?>
          <?php else: ?>
            <p class="muted">No posts yet.</p>
          <?php endif; ?>
        </div>

      </main>
    </div>
  </div>

<?php endif; ?>
<?php require __DIR__ . '/../../app/views/footer.php'; ?>

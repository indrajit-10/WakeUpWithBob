<?php
/**
 * Admin · Ask Bob  (  /admin/ask-bob.php  )
 * The topics readers sent from the Ask Bob page, newest first, 20 per page.
 * After writing about a topic Bob marks it Done — or Rejected if he won't cover
 * it. "Back to New" undoes either. Private: never shown on the public site.
 */
require __DIR__ . '/../../app/admin.php';

if (!admin_logged_in()) {
    redirect('/admin/');
}

$filters = ['new' => 'New', 'done' => 'Done', 'rejected' => 'Rejected', 'all' => 'All'];
$pick    = static fn (mixed $v): string => (is_string($v) && isset($filters[$v])) ? $v : 'new';
$filter  = $pick($_GET['filter'] ?? 'new');
$perPage = 20;
$page    = max(1, is_scalar($_GET['page'] ?? null) ? (int) $_GET['page'] : 1);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $id     = post_int('id');
    $status = is_string($_POST['status'] ?? null) ? $_POST['status'] : '';
    if ($id > 0) {
        askbob_set_status($id, $status);
    }
    $back = $pick($_POST['filter'] ?? 'new');
    $p    = post_int('page');
    redirect('/admin/ask-bob.php?filter=' . $back . ($p > 1 ? '&page=' . $p : ''));
}

// How many in each state, for the tab labels.
$counts = ['new' => 0, 'done' => 0, 'rejected' => 0];
foreach ($pdo->query('SELECT status, COUNT(*) AS n FROM ask_bob GROUP BY status') as $row) {
    if (isset($counts[$row['status']])) {
        $counts[$row['status']] = (int) $row['n'];
    }
}
$counts['all'] = array_sum($counts);

$total      = $counts[$filter];
$totalPages = max(1, (int) ceil($total / $perPage));
$page       = min($page, $totalPages);      // marking the last one on a page moves you back a page
$where      = $filter === 'all' ? '' : 'WHERE status = ?';
$stmt = $pdo->prepare("SELECT * FROM ask_bob $where ORDER BY created_at DESC, id DESC LIMIT ? OFFSET ?");
$i = 1;
if ($filter !== 'all') {
    $stmt->bindValue($i++, $filter);
}
$stmt->bindValue($i++, $perPage, PDO::PARAM_INT);
$stmt->bindValue($i, ($page - 1) * $perPage, PDO::PARAM_INT);
$stmt->execute();
$items = $stmt->fetchAll();

/** "2 Dec 2026, 10:15 am IST" in the site's time zone. */
$when = static fn (string $utc): string => date('j M Y, g:i a T', db_time($utc));

/** The buttons for one topic: the two other states. */
$actions = [
    'new'      => ['done' => 'Done', 'rejected' => 'Rejected'],
    'done'     => ['rejected' => 'Rejected', 'new' => 'Back to New'],
    'rejected' => ['done' => 'Done', 'new' => 'Back to New'],
];

$pageTitle  = 'Ask Bob · ' . SITE_NAME;
$showSearch = false;
require __DIR__ . '/../../app/views/header.php';
?>
<div class="app admin-app">
  <div class="admin-shell">
    <?php include __DIR__ . '/_sidebar.php'; ?>
    <main class="admin-main">
      <div class="admin-header">
        <div>
          <h1>Ask Bob</h1>
          <p class="muted">Topics readers would like Bob to write about, sent from the Ask Bob page. Private — never shown publicly. After writing about one, mark it Done; mark it Rejected if you won’t cover it.</p>
        </div>
      </div>

      <div class="admin-card">
        <div class="admin-card-head">
          <h2><?= e($filters[$filter]) ?> topics</h2>
          <div class="filter-tabs">
            <?php foreach ($filters as $key => $label): ?>
              <a class="filter-tab<?= $filter === $key ? ' active' : '' ?>" href="/admin/ask-bob.php?filter=<?= e($key) ?>"><?= e($label) ?> (<?= (int) $counts[$key] ?>)</a>
            <?php endforeach; ?>
          </div>
        </div>

        <?php if ($items): ?>
          <ul class="inbox-list">
            <?php foreach ($items as $it): $st = isset($actions[$it['status']]) ? $it['status'] : 'new'; ?>
              <li class="inbox-item askbob-item">
                <div class="askbob-head">
                  <span class="askbob-status askbob-status--<?= e($st) ?>"><?= e($filters[$st]) ?></span>
                  <?php if ($st !== 'new' && !empty($it['status_at'])): ?>
                    <span class="inbox-meta">marked <?= e(strtolower($filters[$st])) ?> on <?= e($when($it['status_at'])) ?></span>
                  <?php endif; ?>
                </div>
                <div class="inbox-body askbob-topic"><?= e($it['topic']) ?></div>
                <dl class="askbob-fields">
                  <div><dt>Name</dt><dd><?= $it['name'] !== '' ? e($it['name']) : '—' ?></dd></div>
                  <div><dt>Email</dt><dd><?php if ($it['email'] !== ''): ?><a href="mailto:<?= e($it['email']) ?>"><?= e($it['email']) ?></a><?php else: ?>—<?php endif; ?></dd></div>
                  <div><dt>Sent</dt><dd><?= e($when($it['created_at'])) ?></dd></div>
                </dl>
                <form method="post" action="/admin/ask-bob.php" class="inbox-actions">
                  <?= csrf_field() ?>
                  <input type="hidden" name="id" value="<?= (int) $it['id'] ?>">
                  <input type="hidden" name="filter" value="<?= e($filter) ?>">
                  <input type="hidden" name="page" value="<?= (int) $page ?>">
                  <?php foreach ($actions[$st] as $to => $label): ?>
                    <button class="pill askbob-to-<?= e($to) ?>" type="submit" name="status" value="<?= e($to) ?>"><?= e($label) ?></button>
                  <?php endforeach; ?>
                </form>
              </li>
            <?php endforeach; ?>
          </ul>

          <?php if ($totalPages > 1): ?>
            <nav class="pagination">
              <a class="page-link<?= $page <= 1 ? ' disabled' : '' ?>" href="/admin/ask-bob.php?filter=<?= e($filter) ?>&amp;page=<?= max(1, $page - 1) ?>">← Prev</a>
              <span class="page-info">Page <?= (int) $page ?> of <?= (int) $totalPages ?> · <?= (int) $total ?> topics</span>
              <a class="page-link<?= $page >= $totalPages ? ' disabled' : '' ?>" href="/admin/ask-bob.php?filter=<?= e($filter) ?>&amp;page=<?= min($totalPages, $page + 1) ?>">Next →</a>
            </nav>
          <?php endif; ?>
        <?php else: ?>
          <p class="muted"><?= $filter === 'new' ? 'No new topics right now.' : 'Nothing here yet.' ?></p>
        <?php endif; ?>
      </div>
    </main>
  </div>
</div>
<?php require __DIR__ . '/../../app/views/footer.php'; ?>

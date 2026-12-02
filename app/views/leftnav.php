<?php
/**
 * Shared left navigation — used by the desktop rail AND the mobile drawer:
 * the page links, then the Events buttons managed in Admin → Settings.
 * Set $navActive to 'home' | 'archive' | 'engaging' | 'about' before including
 * to highlight the current item.
 */
$navActive = $navActive ?? '';
?>
<a class="nav<?= $navActive === 'home' ? ' active' : '' ?>" href="/"><svg class="ico"><use href="#i-home"/></svg>Home</a>
<a class="nav<?= $navActive === 'archive' ? ' active' : '' ?>" href="/archive.php"><svg class="ico"><use href="#i-clock"/></svg>Archive</a>
<a class="nav<?= $navActive === 'engaging' ? ' active' : '' ?>" href="/?sort=engaging"><svg class="ico"><use href="#i-comment"/></svg>Most Engaging</a>
<a class="nav<?= $navActive === 'about' ? ' active' : '' ?>" href="/about.php"><svg class="ico"><use href="#i-info"/></svg>About Bob</a>

<?php /* Events buttons — edited in Admin → Settings → Events buttons (app/ctas.php).
         Same box and look as before; the box is left out when no button is shown.
         Open in a new tab; plain "noopener" (no "noreferrer") so 123greetings.com
         can see the visit came from here. */
if (is_file(__DIR__ . '/../ctas.php')) { require_once __DIR__ . '/../ctas.php'; }   // never break the page if it is missing
if (function_exists('event_buttons') && ($__events = event_buttons())): ?>
<div class="widget cta-widget" style="margin-top: 20px;">
  <div class="widget-b" style="border-radius: 5px;padding: 10px 7px;gap: 10px;">
    <?php foreach ($__events as $__ev): ?>
      <a class="btn-orange btn-maroon" href="<?= e($__ev['url']) ?>" target="_blank" rel="noopener"><?= event_button_icon_svg($__ev['icon']) ?><?= e($__ev['text']) ?></a>
    <?php endforeach; ?>
  </div>
</div>
<?php endif; ?>

<?php
/** Right rail: the Ask Bob button, Bob's card with "Send Email To Bob", and the
 *  subscribe box. Also shown inside the hamburger menu wherever the right column
 *  is hidden, so this file is included twice per page (no ids in here).
 *  (The flash confirmation is rendered once as a top banner in header.php.) */
if (is_file(__DIR__ . '/../ctas.php')) { require_once __DIR__ . '/../ctas.php'; }   // never break the page if it is missing
?>
<?php /* "Ask Bob" — same look as "Send Email To Bob". Text, link and on/off are in
         Admin → Settings → Ask Bob; it leads to /ask-bob.php unless Bob changes it. */
if (function_exists('askbob_button') && ($__ask = askbob_button())): ?>
<div class="askbob-wrap">
  <a class="btn-orange" href="<?= e($__ask['url']) ?>"<?= $__ask['external'] ? ' target="_blank" rel="noopener"' : '' ?>><?= e($__ask['text']) ?></a>
</div>
<?php endif; ?>
<div class="widget d-none">
  <div class="widget-h"><svg class="ico ico-sm"><use href="#i-mail"/></svg>Feedback</div>
  <div class="widget-b">
    <p>Spotted a bug, or have an idea to make the mornings better?</p>
	<form method="post" action="/feedback.php">
      <?= csrf_field() ?>
      <textarea class="w-textarea" name="body" placeholder="Your feedback…"></textarea>
	<button class="btn-orange" type="submit">Send feedback</button>
    </form>
  </div>
</div>

<div class="widget">
  <img src="https://human.123greetings.com/assets/img/Bob-Profile.jpg" width="100%" height="auto" alt="Bob Profile Image">
  <div class="widget-b">
    <p>Would you like Bob to cover something or maybe share something with him.</p>
    <a href="https://human.123greetings.com/contact.php" class="btn-orange">Send Email To Bob</a>
  </div>
</div>

<?php /* Subscribe box — directly below "Send Email To Bob". This file is included
         twice per page (desktop right rail + mobile menu), so no ids in here.
         Same handler as the popup: /subscribe.php, which only stores the email. */ ?>
<div class="widget subbox">
  <div class="widget-b">
    <p class="subbox-text">Every day, Bob sits down with a cup of coffee and asks one simple question. You are invited to sit with him.</p>
    <form class="subform" method="post" action="/subscribe.php">
      <?= csrf_field() ?>
      <input type="hidden" name="source" value="sidebar">
      <div style="position:absolute; left:-9999px" aria-hidden="true"><input type="text" name="website" tabindex="-1" autocomplete="off"></div>
      <input class="subform-input" type="email" name="email" required maxlength="254" pattern="[^@\s=+\-][^@\s]*@[A-Za-z0-9.\-]+\.[A-Za-z0-9\-]{2,}" title="Please enter a valid email address, like name@example.com" placeholder="your@email.com" autocomplete="email" aria-label="Your email address">
      <button class="subform-btn" type="submit">Subscribe free</button>
    </form>
  </div>
</div>

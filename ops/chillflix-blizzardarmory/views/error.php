<?php declare(strict_types=1); ?>
<section class="hero-home" style="padding-top:2rem">
  <h1><?= ba_e($title ?? 'Error') ?></h1>
  <p><?= ba_e($message ?? 'Something went wrong.') ?></p>
  <p class="demo-link">
    <a href="<?= ba_e(ba_url('/')) ?>">Back to search</a>
  </p>
</section>

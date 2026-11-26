<?php
/**
 * The maintenance page MaintenanceGate sends while the lease is held. Standalone HTML: no layout, no helper that
 * reads the database, no script. $notice, $unlocked, $unlock_url, $home_url come from MaintenanceGate::respond().
 */
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title><?= $this->text->e(t('Maintenance')) ?></title>
<style>
body { font-family: system-ui, sans-serif; max-width: 34rem; margin: 4rem auto; padding: 0 1rem; color: #222; background: #fff; line-height: 1.5; }
h1 { font-size: 1.4rem; }
.notice { padding: .6rem .8rem; border: 1px solid #ccc; background: #f6f6f6; }
label { display: block; margin-top: 1.5rem; font-weight: 600; }
input[type=text] { font-family: monospace; font-size: 1rem; width: 100%; box-sizing: border-box; padding: .4rem; letter-spacing: .1em; }
button { margin-top: .6rem; padding: .4rem 1rem; }
</style>
</head>
<body>
<?php if ($unlocked): ?>
<h1><?= $this->text->e(t('Maintenance')) ?></h1>
<p class="notice"><?= $this->text->e((string) $notice) ?></p>
<p><a href="<?= $this->text->e($home_url) ?>"><?= $this->text->e(t('Continue to Kanboard')) ?></a></p>
<?php else: ?>
<h1><?= $this->text->e(t('Kanboard is under maintenance')) ?></h1>
<?php if ($notice !== null): ?>
<p class="notice"><?= $this->text->e($notice) ?></p>
<?php endif ?>
<p><?= $this->text->e(t('A database restore or move is running. Please try again in a moment.')) ?></p>
<form method="post" action="<?= $this->text->e($unlock_url) ?>" autocomplete="off">
<label for="lifeboat-code"><?= $this->text->e(t('Unlock code')) ?></label>
<p><?= $this->text->e(t('If the restore or move stopped part-way, the admin who started it can clear the lease with the one-time unlock code shown when it began.')) ?></p>
<input type="text" id="lifeboat-code" name="code" maxlength="64" spellcheck="false" autocapitalize="characters" required>
<button type="submit"><?= $this->text->e(t('Unlock')) ?></button>
</form>
<?php endif ?>
</body>
</html>

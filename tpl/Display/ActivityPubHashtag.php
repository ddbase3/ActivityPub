<?php declare(strict_types=1);
$e = static fn($value): string => htmlspecialchars((string)$value,ENT_QUOTES | ENT_SUBSTITUTE,'UTF-8');
?>
<!doctype html>
<html lang="<?= $e($this->_['language']) ?>" dir="<?= $this->_['language'] === 'ar' ? 'rtl' : 'ltr' ?>">
<head>
	<meta charset="utf-8">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<meta name="robots" content="noindex, follow">
	<title><?= $e($this->_['tag']) ?></title>
</head>
<body>
	<main>
		<h1><?= $e($this->_['tag']) ?></h1>
		<?php if (!$this->_['items']): ?>
			<p><?= $e($this->_['empty']) ?></p>
		<?php else: ?>
			<ul>
				<?php foreach ($this->_['items'] as $item): ?>
					<li><a href="<?= $e($item['url']) ?>"><?= $e($item['title']) ?></a></li>
				<?php endforeach; ?>
			</ul>
		<?php endif; ?>
		<?php if ($this->_['nextUrl'] !== null): ?>
			<p><a rel="next" href="<?= $e($this->_['nextUrl']) ?>"><?= $e($this->_['next']) ?></a></p>
		<?php endif; ?>
	</main>
</body>
</html>

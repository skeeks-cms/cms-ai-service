<?php

use yii\helpers\Html;
use yii\helpers\Json;

/**
 * Standalone, as the consent screen of the sign-in server: nothing of the site runs beside the code.
 *
 * @var string $nonce
 * @var string[] $scripts
 * @var yii\web\IdentityInterface $user
 * @var string $site
 * @var bool $other the chat is open under another account than the CRM in this browser
 * @var string $back
 * @var array $protection
 * @var string $send
 * @var string $check
 */
$name = trim((string)($user->displayName ?? ''));
?><!doctype html>
<html lang="ru">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>Подтвердите телефон</title>
<style nonce="<?= $nonce ?>">
:root{color-scheme:light;--bg:#f3f4f6;--card:#fff;--text:#1c2026;--muted:#5b6472;--line:#8b94a1;--soft:#e2e5ea;--main:#1f6feb;--on:#fff;--bad:#a3261a}
@media (prefers-color-scheme:dark){:root:not([data-sx-theme=light]){color-scheme:dark;--bg:#0f1216;--card:#191d23;--text:#e7eaee;--muted:#a0a8b4;--line:#6b7480;--soft:#2b313a;--main:#4c8dff;--on:#0b1220;--bad:#ffb3a8}}
:root[data-sx-theme=dark]{color-scheme:dark;--bg:#0f1216;--card:#191d23;--text:#e7eaee;--muted:#a0a8b4;--line:#6b7480;--soft:#2b313a;--main:#4c8dff;--on:#0b1220;--bad:#ffb3a8}
*{box-sizing:border-box}[hidden]{display:none!important}
body{margin:0;min-height:100vh;padding:24px 16px;display:flex;justify-content:center;align-items:flex-start;background:var(--bg);color:var(--text);font:16px/1.5 system-ui,-apple-system,"Segoe UI",Roboto,Arial,sans-serif}
main{width:100%;max-width:440px;padding:24px;background:var(--card);border:1px solid var(--soft);border-radius:16px}
h1{margin:0 0 8px;font-size:22px;line-height:1.25}p{margin:0 0 16px;color:var(--muted);overflow-wrap:anywhere}
label{display:block;margin:0 0 6px;font-weight:600}
input{width:100%;min-height:48px;margin:0 0 16px;padding:10px 14px;border:1px solid var(--line);border-radius:10px;background:var(--card);color:var(--text);font:inherit}
button,.link{display:block;width:100%;min-height:48px;padding:12px 16px;border:0;border-radius:10px;font:inherit;font-weight:600;text-align:center;text-decoration:none;cursor:pointer}
button{background:var(--main);color:var(--on)}button:disabled{opacity:.6;cursor:default}
.link{margin-top:8px;background:none;color:var(--text);border:1px solid var(--soft)}
.bad{color:var(--bad)}:focus-visible{outline:3px solid var(--main);outline-offset:2px}
@media (max-width:480px){body{padding:0}main{min-height:100vh;border:0;border-radius:0;padding:20px 16px}}
</style>
<script nonce="<?= $nonce ?>">try{const t=localStorage.getItem("sx-theme-mode");if(t==="light"||t==="dark")document.documentElement.setAttribute("data-sx-theme",t);}catch{}</script>
</head>
<body>
<main>
<h1>Подтвердите телефон</h1>
<?php if ($other) : ?>
<p>Чат открыт под одной учётной записью SkeekS, а здесь вы вошли под другой<?= $name !== '' ? ': ' . Html::encode($name) : '' ?>. Вернитесь в чат, нажмите «Выйти» и войдите снова.</p>
<a class="link" href="<?= Html::encode($back) ?>">Вернуться в чат</a>
<?php else : ?>
<p>После этого вы получите бесплатные юниты и вернётесь в чат <?= Html::encode($site) ?>. Набранный текст сохранится.</p>
<form id="first">
<label for="phone">Телефон</label>
<input id="phone" type="tel" name="phone" autocomplete="tel" inputmode="tel" maxlength="30" placeholder="+7 900 000-00-00" required autofocus>
<button type="submit">Получить код в SMS</button>
</form>
<form id="second" hidden>
<p>Код отправлен на <b id="sent"></b></p>
<label for="code">Код из SMS</label>
<input id="code" name="code" autocomplete="one-time-code" inputmode="numeric" maxlength="8" required>
<button type="submit">Подтвердить</button>
<button type="button" class="link" id="again">Другой номер или новый код</button>
</form>
<p class="bad" id="error" role="alert" hidden></p>
<a class="link" href="<?= Html::encode($back) ?>">Вернуться в чат</a>
<?php endif; ?>
</main>
<?php if (!$other) : ?>
<script nonce="<?= $nonce ?>">var sxAuthProtection=<?= Json::htmlEncode($protection) ?>;</script>
<?php foreach ($scripts as $src) : ?><script nonce="<?= $nonce ?>" src="<?= Html::encode($src) ?>"></script>
<?php endforeach; ?>
<script nonce="<?= $nonce ?>">
(function($){
const el=id=>document.getElementById(id),token=<?= Json::htmlEncode([Yii::$app->request->csrfParam, Yii::$app->request->getCsrfToken()]) ?>;
const say=text=>{el("error").textContent=text;el("error").hidden=!text;};
const show=second=>{el("first").hidden=second;el("second").hidden=!second;el(second?"code":"phone").focus();};
/* The browser check of login codes is a transport of jQuery: another way of sending would be refused. */
const post=(form,url,data,done)=>{
 const button=form.querySelector("button[type=submit]");button.disabled=true;say("");
 $.ajax({url,method:"POST",dataType:"json",data:{...data,[token[0]]:token[1]}}).done(d=>d.ok?done(d):say(d.error)).fail(()=>say("Не получилось связаться с сервером. Обновите страницу и повторите.")).always(()=>{button.disabled=false;});
};
el("first").onsubmit=e=>{e.preventDefault();post(e.target,<?= Json::htmlEncode($send) ?>,{phone:el("phone").value},d=>{el("sent").textContent=d.phone;el("code").value="";show(true);});};
el("second").onsubmit=e=>{e.preventDefault();post(e.target,<?= Json::htmlEncode($check) ?>,{code:el("code").value},d=>{location.replace(d.back);});};
el("again").onclick=()=>{say("");show(false);};
})(jQuery);
</script>
<?php endif; ?>
</body>
</html>

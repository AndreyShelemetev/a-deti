<?php
/** Родителям /rodytelyam/: вопросы по темам, сохранённая памятка и статьи. */
declare(strict_types=1);
require_once dirname(__DIR__) . '/parents-faq.php';

$page = at_page('rodytelyam');
if ($page === null) {
    require __DIR__ . '/notfound.php';
    return;
}
$articles = at_latest_posts('ARTICLE', 3);
at_page_start(['key' => 'page-rodytelyam', 'title' => $page['seo_title'] ?: $page['title'], 'description' => (string) $page['meta_description'], 'keywords' => (string) $page['meta_keywords'], 'canonical' => '/rodytelyam/']);
at_page_shell_open('page-rodytelyam', $page['title'], [['name' => $page['title']]], '', false, true);
echo '<div class="parents-page"><section class="parents-intro" aria-label="Подготовка к поездке"><div class="parents-intro-copy"><h2>Готовимся к поездке вместе</h2><p>От выбора смены до сборов в дорогу — собрали ответы на частые вопросы родителей. Подробности конкретной программы уточняйте на странице тура и у менеджера А-тур.</p></div><div class="parents-quick-links"><a href="/tour/">' . at_icon('file-check') . '<span><strong>Документы в лагерь</strong><span>Список — на странице выбранного тура</span></span>' . at_icon('arrow-right') . '</a><a href="/transfer-do-lagerya/">' . at_icon('plane') . '<span><strong>Трансфер до лагеря</strong><span>Поездка и сопровождение детей</span></span>' . at_icon('arrow-right') . '</a></div></section>';
echo at_parents_faq_render();
echo '<section class="parents-contact" aria-labelledby="parents-contact-title"><div><h2 id="parents-contact-title">Остался вопрос о поездке?</h2><p>Расскажите о возрасте ребёнка, датах и выбранной программе. Менеджер поможет разобраться в деталях.</p></div><div class="parents-contact-actions"><button type="button" class="btn-primary" data-modal="request">Задать вопрос</button><a href="/kak-nas-nayti/" class="btn-outline">Контакты А-тур</a></div></section>';
if (trim((string) $page['html']) !== '') {
    echo '<details class="parents-memo"><summary>Дополнительная памятка родителям</summary><div>' . at_rich((string) $page['html']) . '</div></details>';
}
if ($articles) {
    echo '<section class="mt-10"><div class="section-row"><h2 class="section-title section-title-sm">Полезные статьи</h2><a href="/stati/" class="btn-ghost">Все статьи</a></div><div class="post-grid mt-5">';
    foreach ($articles as $p) {
        echo at_post_card($p);
    }
    echo '</div></section>';
}
echo '</div>';
at_page_shell_close(false);
at_page_end();

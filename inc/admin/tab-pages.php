<?php
/** Текстовые страницы: открываются по /<slug>/ без правки кода. */
declare(strict_types=1);
require_once dirname(__DIR__) . '/parents-faq.php';

function adm_tab_pages(): string
{
    $faqUrl = adm_url('pages', ['section' => 'parents-faq']);
    $nav = '<div class="filters"><a href="' . adm_url('pages') . '"' . (($_GET['section'] ?? '') !== 'parents-faq' ? ' class="on"' : '') . '>Текстовые страницы</a><a href="' . $faqUrl . '"' . (($_GET['section'] ?? '') === 'parents-faq' ? ' class="on"' : '') . '>Родителям: вопросы и ответы</a></div>';
    if (($_GET['section'] ?? '') === 'parents-faq') { return $nav . adm_parents_faq(); }
    return $nav . adm_crud('pages', [
        'table' => 'pages', 'one' => 'страницу', 'order' => 'id', 'perPage' => 100, 'search' => ['title', 'slug'],
        'intro' => 'Страница открывается по адресу /&lt;slug&gt;/. Особые страницы (kak-nas-nayti, agentstvam, rodytelyam, transfer-do-lagerya, pay, pay-cashback) выводятся своими шаблонами, но текст и заголовок берут отсюда. Текст страницы «Родителям» — дополнительная памятка. <a href="' . $faqUrl . '">Вопросы и ответы для родителей редактируются отдельно →</a>',
        'viewUrl' => static fn(array $r): string => str_starts_with((string) $r['slug'], 'pay') ? '/pay/' . ($r['slug'] === 'pay-cashback' ? 'cashback/' : '') : '/' . $r['slug'] . '/',
        'fields' => [
            'title'            => ['label' => 'Заголовок', 'required' => true, 'max' => 300],
            'slug'             => ['label' => 'URL (slug)', 'type' => 'slug', 'from' => 'title', 'unique' => true],
            'html'             => ['label' => 'Текст', 'type' => 'html', 'rows' => 18],
            'is_published'     => ['label' => 'Опубликована', 'type' => 'checkbox', 'side' => true, 'default' => 1],
            'seo_title'        => ['label' => 'Title', 'nullable' => true, 'max' => 300, 'side' => true],
            'meta_description' => ['label' => 'Description', 'type' => 'textarea', 'nullable' => true, 'max' => 500, 'side' => true],
            'meta_keywords'    => ['label' => 'Keywords', 'nullable' => true, 'max' => 500, 'side' => true],
        ],
        'columns' => ['title' => 'Заголовок', 'slug' => ['Адрес', static fn(array $r): string => '/' . adm_e($r['slug']) . '/'], 'is_published' => ['Статус', static fn(array $r): string => $r['is_published'] ? 'опубликована' : 'скрыта']],
    ]);
}

/** Обычная форма с тем же CSRF, что и остальные вкладки админки. */
function adm_parents_faq(): string
{
    $items = at_parents_faq();
    $errors = [];
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && ($_POST['action'] ?? '') === 'save-parents-faq') {
        // Концевой маркер не даёт затёреть список при обрезанном POST (max_input_vars / post_max_size).
        if (($_POST['parents_faq_complete'] ?? '') !== '1') {
            $errors[] = 'Форма получена не полностью. Обновите страницу и повторите сохранение.';
        } else {
            $result = at_parents_faq_validate($_POST['faq'] ?? []);
            $items = $result['items'];
            $errors = $result['errors'];
            if ($errors === []) {
                at_set_setting('parents.faq', $result['json']);
                adm_redirect('pages', ['section' => 'parents-faq', 'ok' => 1, 'msg' => 'Вопросы для родителей сохранены.']);
            }
        }
    }
    $html = '<div class="card"><h2>Родителям: вопросы и ответы</h2><p>Вопросы сгруппированы по названию категории. Категории и вопросы показываются в порядке строк формы. Текст ответа — обычный текст; пустая строка начинает новый абзац.</p><p>Снимите отметку показа, чтобы временно скрыть вопрос. Для полного удаления отметьте «Удалить». До 100 вопросов.</p><a href="/rodytelyam/" target="_blank" rel="noopener">Открыть страницу на сайте ↗</a></div>';
    if ($errors !== []) { $html .= '<div class="alert err">' . implode('<br>', array_map('adm_e', $errors)) . '</div>'; }
    $html .= adm_form_open('save-parents-faq');
    $count = count($items);
    if ($count < 100) { $items[] = ['category' => '', 'question' => '', 'answer' => '', 'active' => true]; }
    foreach ($items as $i => $item) {
        $new = $i === $count;
        $summary = $new ? 'Добавить вопрос' : 'Вопрос ' . ($i + 1) . ' — ' . $item['question'];
        $html .= '<details class="card parents-faq-editor"' . ($new || $errors !== [] ? ' open' : '') . '><summary>' . adm_e($summary) . (!$new && empty($item['active']) ? '<span class="parents-faq-editor-status">Скрыт</span>' : '') . '</summary><div class="parents-faq-editor-fields">'
            . ($new ? '<input type="hidden" name="faq[' . $i . '][new]" value="1">' : '')
            . adm_input('faq[' . $i . '][category]', $item['category'], 'Категория', ['maxlength' => 120], 'Одинаковое название объединяет вопросы. Без названия — «Общие вопросы».')
            . adm_textarea('faq[' . $i . '][question]', $item['question'], 'Вопрос', ['rows' => 2, 'maxlength' => 300])
            . adm_textarea('faq[' . $i . '][answer]', $item['answer'], 'Ответ', ['rows' => 5, 'maxlength' => 4000])
            . '<label><input type="checkbox" name="faq[' . $i . '][active]" value="1"' . (!empty($item['active']) ? ' checked' : '') . '> Показывать на сайте</label>'
            . (!$new ? '<label><input type="checkbox" name="faq[' . $i . '][remove]" value="1"> Удалить этот вопрос</label>' : '') . '</div></details>';
    }
    return $html . '<input type="hidden" name="parents_faq_complete" value="1"><button class="btn" type="submit">Сохранить вопросы</button></form>';
}

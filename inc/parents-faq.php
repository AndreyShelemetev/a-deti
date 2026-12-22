<?php
/** Вопросы родителей: обычный текст, категории и порядок из настройки parents.faq. */
declare(strict_types=1);

/** @return list<array{category:string,question:string,answer:string,active:bool}> */
function at_parents_faq_normalize(mixed $items): array
{
    if (!is_array($items) || !array_is_list($items)) { return []; }
    $out = [];
    foreach (array_slice($items, 0, 100) as $item) {
        if (!is_array($item) || !is_string($item['question'] ?? null) || !is_string($item['answer'] ?? null)) { continue; }
        $question = mb_substr(trim($item['question']), 0, 300);
        $answer = mb_substr(trim($item['answer']), 0, 4000);
        $category = mb_substr(trim(is_string($item['category'] ?? null) ? $item['category'] : ''), 0, 120);
        if ($question === '' || $answer === '') { continue; }
        $out[] = ['category' => $category !== '' ? $category : 'Общие вопросы', 'question' => $question, 'answer' => $answer, 'active' => !empty($item['active'])];
    }
    return $out;
}

/** Сохранённый пустой список остаётся пустым: содержимое не восстанавливается из файла. */
function at_parents_faq(): array
{
    return at_parents_faq_normalize(json_decode(at_setting('parents.faq'), true));
}

/**
 * Проверяет форму до записи. Пустую новую строку можно оставить; существующую
 * запись удаляет только явная отметка, а снятая отметка показа её сохраняет.
 * @return array{items:array,errors:list<string>,json:string}
 */
function at_parents_faq_validate(mixed $rows): array
{
    $items = [];
    $errors = [];
    if (!is_array($rows) || count($rows) > 101) {
        return ['items' => [], 'errors' => ['Можно сохранить не более 100 вопросов.'], 'json' => ''];
    }
    foreach ($rows as $row) {
        if (!is_array($row)) {
            $errors[] = 'Не удалось прочитать вопрос. Обновите страницу и повторите сохранение.';
            continue;
        }
        if (!empty($row['remove'])) { continue; }
        $item = ['active' => !empty($row['active'])];
        foreach (['category' => 120, 'question' => 300, 'answer' => 4000] as $field => $max) {
            if (!is_string($row[$field] ?? null)) {
                $errors[] = 'Форма получена не полностью. Обновите страницу и повторите сохранение.';
                $item[$field] = '';
                continue;
            }
            $item[$field] = trim($row[$field]);
            if (mb_strlen($item[$field]) > $max) {
                $label = ['category' => 'Категория', 'question' => 'Вопрос', 'answer' => 'Ответ'][$field];
                $errors[] = 'Поле «' . $label . '» должно содержать не более ' . $max . ' символов.';
            }
        }
        if (!empty($row['new']) && $item['category'] === '' && $item['question'] === '' && $item['answer'] === '') { continue; }
        if ($item['question'] === '' || $item['answer'] === '') {
            $errors[] = 'Заполните вопрос и ответ. Чтобы удалить существующий вопрос, отметьте «Удалить».';
        }
        if ($item['category'] === '') { $item['category'] = 'Общие вопросы'; }
        $items[] = $item;
    }
    if (count($items) > 100) { $errors[] = 'Можно сохранить не более 100 вопросов.'; }
    $json = json_encode($items, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json === false) {
        $errors[] = 'Не удалось прочитать текст. Проверьте символы в вопросах и ответах.';
        $json = '';
    } elseif (strlen($json) > 2000000) {
        $errors[] = 'Слишком большой объём вопросов и ответов. Сократите текст.';
    }
    return ['items' => $items, 'errors' => array_values(array_unique($errors)), 'json' => $json];
}

/** Нативные details доступны с клавиатуры и работают без JavaScript. */
function at_parents_faq_render(?array $items = null): string
{
    $groups = [];
    foreach (at_parents_faq_normalize($items ?? at_parents_faq()) as $item) {
        if (!$item['active']) { continue; }
        $groups[$item['category']][] = $item;
    }
    if ($groups === []) { return ''; }
    $html = '<section class="parents-faq" aria-labelledby="parents-faq-title"><div class="parents-faq-heading"><h2 id="parents-faq-title">Вопросы и ответы</h2><p>Выберите тему и откройте нужный вопрос.</p></div><nav class="parents-faq-nav" aria-label="Темы вопросов">';
    $i = 0;
    foreach ($groups as $category => $questions) {
        $html .= '<a href="#parents-faq-category-' . ++$i . '">' . at_e((string) $category) . '<span>' . count($questions) . '</span></a>';
    }
    $html .= '</nav><div class="parents-faq-groups">';
    $i = 0;
    foreach ($groups as $category => $questions) {
        $id = 'parents-faq-category-' . ++$i;
        $html .= '<section class="parents-faq-group" aria-labelledby="' . $id . '"><h3 id="' . $id . '">' . at_e((string) $category) . '</h3><div class="parents-faq-list">';
        foreach ($questions as $item) {
            $html .= '<details class="parents-faq-item"><summary>' . at_e($item['question']) . '</summary><div class="parents-faq-answer">';
            foreach (preg_split('~\R\s*\R~u', $item['answer']) ?: [] as $paragraph) {
                if (trim($paragraph) !== '') { $html .= '<p>' . nl2br(at_e(trim($paragraph)), false) . '</p>'; }
            }
            $html .= '</div></details>';
        }
        $html .= '</div></section>';
    }
    return $html . '</div></section>';
}

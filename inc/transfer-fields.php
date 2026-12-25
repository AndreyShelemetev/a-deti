<?php
/** Four plain transfer fields backed by the existing section HTML; unknown content stays editable. */
declare(strict_types=1);

/** Normalize display text without interpreting a price, currency, route or condition. */
function at_transfer_fields_text(string $text): string
{
    return trim((string) preg_replace('~[\s\x{00a0}]+~u', ' ', $text));
}

/** @return array{title:string,price:string,route:string,included:string,extra_html:string} */
function at_transfer_fields_values(array $fields): array
{
    $out = [];
    foreach (['title', 'price', 'route', 'included', 'extra_html'] as $key) {
        $out[$key] = str_replace(["\r\n", "\r"], "\n", (string) ($fields[$key] ?? ''));
    }
    return $out;
}

/**
 * Only remove text that is confidently represented by a field. Links, media,
 * explanatory paragraphs and unrecognized layouts remain in extra_html.
 * _original_* are server-side metadata: merge a freshly decoded section with
 * the posted five values so an unchanged submission preserves its exact HTML.
 *
 * @return array{title:string,price:string,route:string,included:string,extra_html:string,_original_html:string,_original_fields:array}
 */
function at_transfer_fields_decode(string $html): array
{
    $fields = at_transfer_fields_values([]);
    $finish = static function(array $values) use ($html): array {
        $values['_original_html'] = $html;
        $values['_original_fields'] = at_transfer_fields_values($values);
        return $values;
    };
    if (trim($html) === '') return $finish($fields);
    if (!class_exists('DOMDocument')) {
        $fields['extra_html'] = $html;
        return $finish($fields);
    }
    $previous = libxml_use_internal_errors(true);
    $doc = new DOMDocument('1.0', 'UTF-8');
    $loaded = $doc->loadHTML('<?xml encoding="UTF-8"><div id="at-transfer-fields-root">'.$html.'</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    $root = $doc->getElementById('at-transfer-fields-root');
    if (!$loaded || !$root) {
        $fields['extra_html'] = $html;
        return $finish($fields);
    }
    $xp = new DOMXPath($doc);
    $hasClass = static fn(DOMElement $node, string $class): bool => in_array($class, preg_split('~\s+~', trim($node->getAttribute('class'))), true);
    $classQuery = static fn(string $class): string => 'contains(concat(" ",normalize-space(@class)," ")," '.$class.' ")';
    $inner = static function(DOMNode $node) use ($doc): string {
        $out = '';
        foreach ($node->childNodes as $child) $out .= $doc->saveHTML($child);
        return $out;
    };
    // The explicitly retained rich remainder is opaque to field detection.
    $extra = [];
    foreach (iterator_to_array($xp->query('.//*['.$classQuery('tour-transfer__extra').']', $root)) as $node) {
        $extra[] = $inner($node);
        $node->parentNode?->removeChild($node);
    }
    $cards = $xp->query('.//*['.$classQuery('transfer').']', $root);
    if ($cards->length > 1) {
        $fields['extra_html'] = $html;
        return $finish($fields);
    }
    // Plain fields cannot faithfully represent linked text, pictures or nested lists.
    $simple = static function(DOMNode $node) use (&$simple): bool {
        if ($node instanceof DOMText) return true;
        if (!$node instanceof DOMElement) return false;
        if (!in_array(strtolower($node->tagName), ['span','strong','b','em','i','u','sup','sub','br'], true)) return false;
        foreach ($node->attributes as $attribute) if (!in_array(strtolower($attribute->name), ['class','style'], true)) return false;
        foreach ($node->childNodes as $child) if (!$simple($child)) return false;
        return true;
    };
    $plainChildren = static function(DOMNode $node) use ($simple): bool {
        foreach ($node->childNodes as $child) if (!$simple($child)) return false;
        return true;
    };
    $canRemove = static function(DOMElement $node): bool {
        foreach ($node->attributes as $attribute) if (!in_array(strtolower($attribute->name), ['class','style'], true)) return false;
        return true;
    };
    $extract = static function(DOMElement $node, string $key) use (&$fields, $plainChildren, $canRemove): bool {
        if ($fields[$key] !== '' || !$plainChildren($node) || !$canRemove($node)) return false;
        $value = at_transfer_fields_text($node->textContent);
        if ($value === '') return false;
        $fields[$key] = $value;
        $node->parentNode?->removeChild($node);
        return true;
    };
    foreach (['title'=>['tour-transfer__title','ticket-kicker'], 'price'=>['tour-transfer__price-field','transfer__price','ticket-price'], 'route'=>['transfer__route','ticket-route']] as $key=>$classes) {
        foreach ($classes as $class) {
            foreach (iterator_to_array($xp->query('.//*['.$classQuery($class).']', $root)) as $node) $extract($node, $key);
        }
    }
    foreach (iterator_to_array($xp->query('.//*['.$classQuery('transfer').']//h2|.//*['.$classQuery('transfer').']//h3|.//*['.$classQuery('transfer').']//h4', $root)) as $node) {
        $extract($node, 'title');
    }

    // Headings introduce included lists; paragraphs after the list stay rich text.
    $includedHeading = static function(string $text): ?array {
        if (!preg_match('~^В\s+стоимость(?<subject>.*?)\s+вход(?:ит|ят)\s*:\s*(?<items>.*)$~iu', $text, $match)) return null;
        return ['subject'=>trim($match['subject']), 'items'=>trim($match['items'])];
    };
    $genericSubject = static fn(string $subject): bool => preg_match('~^(?:(?:(?:ж\s*/\s*д|железнодорожного|авиа|группового)\s+)?трансфера|авиаперел[её]та)$~iu', $subject) === 1 || $subject === '';
    $headingNodes = [];
    foreach (iterator_to_array($xp->query('.//p|.//strong|.//b|.//div[not(.//p or .//div or .//ul or .//ol)]|.//h2|.//h3|.//h4', $root)) as $node) {
        if (!$node->parentNode || !$plainChildren($node) || !$canRemove($node)) continue;
        $heading = $includedHeading(at_transfer_fields_text($node->textContent));
        if ($heading && $heading['items'] === '') $headingNodes[] = $node;
    }
    $listItems = [];
    foreach (iterator_to_array($xp->query('.//ul', $root)) as $list) {
        $known = $hasClass($list, 'checks');
        for ($parent = $list->parentNode; $parent instanceof DOMElement && $parent !== $root; $parent = $parent->parentNode) {
            if ($hasClass($parent, 'tour-transfer__included')) $known = true;
        }
        $previousNode = $list->previousSibling;
        while (($previousNode instanceof DOMText && at_transfer_fields_text($previousNode->textContent) === '') || ($previousNode instanceof DOMElement && strtolower($previousNode->tagName) === 'br')) $previousNode = $previousNode->previousSibling;
        $textHeading = $previousNode instanceof DOMText ? $includedHeading(at_transfer_fields_text($previousNode->textContent)) : null;
        if ($textHeading && $textHeading['items'] === '') $known = true;
        if ($previousNode instanceof DOMElement && in_array($previousNode, $headingNodes, true)) $known = true;
        $listHeading = $previousNode ? $includedHeading(at_transfer_fields_text($previousNode->textContent)) : null;
        if ($listHeading && !$genericSubject($listHeading['subject']) && !preg_match('~^трансфера\s+([\p{Lu}].+[—–-].+)$~u', $listHeading['subject'])) continue;
        if ($known && $listHeading && $fields['route'] === '' && preg_match('~^трансфера\s+(.+[—–-].+)$~iu', $listHeading['subject'], $route)) $fields['route'] = trim($route[1]);
        if (!$known || !$canRemove($list)) continue;
        $lines = []; $valid = true;
        foreach ($list->childNodes as $item) {
            if ($item instanceof DOMText && at_transfer_fields_text($item->textContent) === '') continue;
            if (!$item instanceof DOMElement || strtolower($item->tagName) !== 'li' || !$plainChildren($item) || !$canRemove($item)) { $valid = false; break; }
            $text = at_transfer_fields_text($item->textContent);
            if ($text === '') { $valid = false; break; }
            $lines[] = $text;
        }
        if (!$valid || !$lines) continue;
        array_push($listItems, ...$lines);
        if (($previousNode instanceof DOMElement && in_array($previousNode, $headingNodes, true)) || ($previousNode instanceof DOMText && $textHeading && $textHeading['items'] === '')) $previousNode->parentNode?->removeChild($previousNode);
        $list->parentNode?->removeChild($list);
    }
    if ($listItems) $fields['included'] = implode("\n", $listItems);

    // Source exports often use standalone text/strong lines separated by <br>.
    // Classed cards above use the same recognition only for their residual text.
    $readLine = static function(string $text) use (&$fields, $includedHeading, $genericSubject): bool {
        $text = at_transfer_fields_text($text);
        if ($text === '') return false;
        if ($fields['title'] === '' && preg_match('~^Групповой\s+(?:ж\s*/\s*д|железнодорожный|авиа(?:перел[её]т|трансфер)|автобусный|трансфер)\b[^.!?]*[.!?]?$~iu', $text)) {
            $fields['title'] = $text;
            return true;
        }
        if ($fields['price'] === '' && preg_match('~^(?:Цена\s+)?по запросу$~iu', $text)) { $fields['price'] = $text; return true; }
        // Retain the entire price sentence, including *, dates and payment conditions.
        if ($fields['price'] === '' && preg_match('~^(?:(?:Стоимость|Цена)\b[^:—–]*?[:—–-]\s*)?(?:от\s+)?\d[\d\s.,]*\s*(?:₽|р(?:уб(?:лей|ля|ль|\.)?)?\.?)(?:\b|(?=\s|[.*,(]|$)).*$~iu', $text)) {
            $fields['price'] = $text;
            return true;
        }
        if ($fields['route'] === '' && preg_match('~^(?:Маршрут\s*:\s*)?[\p{L}\p{N} «»".,]+\s*[—–-]\s*[\p{L}\p{N} «»".,]+\s*[—–-]\s*[\p{L}\p{N} «»".,]+$~u', $text)) {
            $fields['route'] = $text;
            return true;
        }
        $heading = $includedHeading($text);
        if ($heading && $heading['items'] !== '' && $fields['included'] === '') {
            if (!$genericSubject($heading['subject']) && !preg_match('~^трансфера\s+([\p{Lu}].+[—–-].+)$~u', $heading['subject'])) return false;
            // A route embedded in the heading is copied verbatim to its own field.
            if ($fields['route'] === '' && preg_match('~^трансфера\s+(.+[—–-].+)$~iu', $heading['subject'], $route)) $fields['route'] = trim($route[1]);
            // A source comma-separated sentence has no nested markup to lose.
            $items = array_map('trim', preg_split('~\s*,\s*~u', $heading['items']));
            $fields['included'] = implode("\n", array_filter($items, static fn(string $value): bool => $value !== ''));
            return true;
        }
        return false;
    };
    $walk = static function(DOMNode $parent) use (&$walk, $readLine, $plainChildren, $canRemove): void {
        foreach (iterator_to_array($parent->childNodes) as $node) {
            if ($node instanceof DOMElement) {
                $tag = strtolower($node->tagName);
                // Never reinterpret a retained linked/media/list paragraph piecemeal.
                if (in_array($tag, ['a','img','iframe','svg','ul','ol','li','table','figure'], true)) continue;
                if ($plainChildren($node) && $canRemove($node) && $readLine($node->textContent)) {
                    $parent->removeChild($node);
                    continue;
                }
                if (in_array($tag, ['div','section','article','p','strong','b','span','h2','h3','h4','h5'], true)) $walk($node);
            } elseif ($node instanceof DOMText) {
                $lines = preg_split('~\R~u', $node->textContent);
                $remaining = []; $changed = false;
                foreach ($lines as $line) {
                    if ($readLine($line)) $changed = true;
                    else $remaining[] = $line;
                }
                if ($changed) $node->nodeValue = implode("\n", $remaining);
            }
        }
    };
    $walk($root);

    // Remove only empty formatting shells. Preserve all remaining text and media.
    $clean = static function(DOMNode $parent) use (&$clean, $hasClass, $inner): void {
        foreach (iterator_to_array($parent->childNodes) as $node) {
            if (!$node instanceof DOMElement) continue;
            $clean($node);
            $tag = strtolower($node->tagName);
            if (in_array($tag, ['div','p','span','strong','b','h2','h3','h4','h5','ul','li'], true)
                && at_transfer_fields_text($node->textContent) === ''
                && !preg_match('~<(?:img|a|iframe|svg|video|audio|hr)\b~i', $inner($node))
                && !$node->hasAttribute('id') && !$node->hasAttribute('name')) {
                $parent->removeChild($node);
                continue;
            }
            if ($tag === 'div' && ($hasClass($node, 'transfer') || $hasClass($node, 'ticket') || $hasClass($node, 'tour-transfer__summary') || $hasClass($node, 'tour-transfer__included'))) {
                // Unknown descendants survive without nesting another blue card.
                $classes = preg_split('~\s+~', trim($node->getAttribute('class')));
                $classes = array_diff($classes, ['transfer','tile','tile--sky','tour-transfer','tour-transfer--one','ticket','tour-transfer__summary','tour-transfer__included']);
                if ($classes) $node->setAttribute('class', implode(' ', $classes));
                else $node->removeAttribute('class');
                if ($node->attributes->length === 0) {
                    while ($node->firstChild) $parent->insertBefore($node->firstChild, $node);
                    $parent->removeChild($node);
                }
            }
        }
    };
    $clean($root);
    $remainder = $inner($root);
    // Export line breaks and whitespace without content do not form an extra section.
    if (at_transfer_fields_text(strip_tags($remainder)) !== '' || preg_match('~<(?:img|a|iframe|svg|video|audio|hr)\b|\s(?:id|name)=~i', $remainder)) $extra[] = trim($remainder);
    $fields['extra_html'] = implode("\n", array_filter($extra, static fn(string $part): bool => trim($part) !== ''));
    return $finish($fields);
}

/**
 * Plain field values are escaped. The caller must sanitize edited extra_html
 * with at_sanitize_html(), just like the existing section rich-text editor.
 */
function at_transfer_fields_html(array $fields): string
{
    $values = at_transfer_fields_values($fields);
    if (isset($fields['_original_html'], $fields['_original_fields']) && $values === at_transfer_fields_values($fields['_original_fields'])) return (string) $fields['_original_html'];
    foreach ($values as $key=>$value) $values[$key] = trim($value);
    if (!array_filter($values, static fn(string $value): bool => $value !== '')) return '';
    $escape = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $summary = '';
    if ($values['title'] !== '') $summary .= '<h3 class="h3 tour-transfer__title">'.$escape($values['title']).'</h3>';
    if ($values['price'] !== '') {
        if (preg_match('~^(.*?)(?:((?:от\s+)?\d[\d\s.,]*\s*(?:₽|руб(?:лей|ля|ль|\.)?|р\.?)))(.*)$~isu', $values['price'], $price)) {
            $summary .= '<p class="tour-transfer__price-field">'
                . ($price[1] !== '' ? '<span class="tour-transfer__price-note">'.$escape($price[1]).'</span>' : '')
                . '<span class="transfer__price">'.$escape($price[2]).'</span>'
                . ($price[3] !== '' ? '<span class="tour-transfer__price-note">'.$escape($price[3]).'</span>' : '').'</p>';
        } else $summary .= '<p class="transfer__price">'.nl2br($escape($values['price']), false).'</p>';
    }
    if ($values['route'] !== '') $summary .= '<p class="transfer__route">'.nl2br($escape($values['route']), false).'</p>';
    $included = '';
    $lines = array_filter(array_map('trim', explode("\n", $values['included'])), static fn(string $line): bool => $line !== '');
    if ($lines) {
        $included = '<p class="transfer__inc">В стоимость входит:</p><ul class="checks">';
        foreach ($lines as $line) $included .= '<li>'.$escape($line).'</li>';
        $included .= '</ul>';
    }
    $html = '';
    if ($summary !== '' || $included !== '') {
        $both = $summary !== '' && $included !== '';
        $html = '<div class="transfer tile tile--sky tour-transfer'.($both ? '' : ' tour-transfer--one').'">';
        if ($summary !== '') $html .= '<div class="tour-transfer__summary">'.$summary.'</div>';
        if ($included !== '') $html .= '<div class="tour-transfer__included">'.$included.'</div>';
        $html .= '</div>';
    }
    if ($values['extra_html'] !== '') $html .= '<div class="tour-transfer__extra">'.$values['extra_html'].'</div>';
    return $html;
}

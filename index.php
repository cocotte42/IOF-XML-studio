<?php
declare(strict_types=1);
session_start();

function clean_text(?string $v): string {
    if ($v === null) return '';
    $v = str_replace("\xC2\xA0", ' ', $v);
    return trim((string)preg_replace('/\s+/u', ' ', $v));
}

function norm_text(?string $v): string {
    $s = mb_strtolower(clean_text($v), 'UTF-8');
    if ($s === '') return '';

    $s = strtr($s, [
        'œ' => 'oe',
        'æ' => 'ae',
        'ß' => 'ss',
        '’' => "'",
        '‘' => "'",
        '–' => '-',
        '—' => '-',
    ]);

    if (class_exists('Normalizer')) {
        $decomposed = Normalizer::normalize($s, Normalizer::FORM_D);
        if (is_string($decomposed)) {
            $s = (string)preg_replace('/\p{Mn}/u', '', $decomposed);
        }
    } elseif (function_exists('iconv')) {
        $trans = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s);
        if (is_string($trans) && $trans !== '') {
            $s = $trans;
        }
    }

    $s = (string)preg_replace('/\s*-\s*/u', '-', $s);
    $s = (string)preg_replace('/\s+/u', ' ', $s);
    return trim($s);
}

function detect_delimiter(string $path): string {
    $sample = (string)file_get_contents($path, false, null, 0, 4096);
    $sample = preg_replace('/^\xEF\xBB\xBF/', '', $sample) ?? $sample;
    $counts = [
        ';'  => substr_count($sample, ';'),
        ','  => substr_count($sample, ','),
        "\t" => substr_count($sample, "\t"),
        '|'  => substr_count($sample, '|'),
    ];
    arsort($counts);
    $best = (string)array_key_first($counts);
    return $counts[$best] > 0 ? $best : ';';
}

function parse_csv_source(string $path): array {
    $delim = detect_delimiter($path);
    $handle = fopen($path, 'r');
    if (!$handle) {
        throw new RuntimeException("Impossible d'ouvrir le fichier CSV.");
    }

    $fields = [];
    $rows = [];
    $headers = null;

    while (($line = fgetcsv($handle, 0, $delim)) !== false) {
        if ($line === [null] || count(array_filter($line, fn($c) => clean_text((string)$c) !== '')) === 0) {
            continue;
        }
        if ($headers === null) {
            $headers = [];
            foreach ($line as $idx => $h) {
                $hClean = clean_text((string)$h);
                if ($hClean === '') $hClean = 'col_' . ($idx + 1);
                if (in_array($hClean, $headers, true)) {
                    $hClean .= '_' . ($idx + 1);
                }
                $headers[] = $hClean;
                $fields[] = $hClean;
            }
            continue;
        }

        $row = [];
        foreach ($headers as $idx => $colName) {
            $row[$colName] = clean_text((string)($line[$idx] ?? ''));
        }
        $rows[] = $row;
    }
    fclose($handle);

    return ['kind' => 'csv', 'fields' => $fields, 'rows' => $rows];
}

function parse_xml_source(string $path): array {
    $prev = libxml_use_internal_errors(true);
    $sx = simplexml_load_file($path);
    if ($sx === false) {
        $errs = array_map(fn($e) => trim($e->message), libxml_get_errors());
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        throw new RuntimeException("XML invalide : " . implode(' | ', $errs));
    }
    libxml_clear_errors();
    libxml_use_internal_errors($prev);

    $dom = dom_import_simplexml($sx);

    $entries = [];
    foreach ($dom->ownerDocument->getElementsByTagName('*') as $el) {
        if (in_array($el->localName, ['Competitor', 'PersonEntry', 'Entry', 'Participant'], true)) {
            $entries[] = $el;
        }
    }

    if (empty($entries)) {
        $root = $dom->ownerDocument->documentElement;
        $countByName = [];
        foreach ($root->childNodes as $child) {
            if ($child->nodeType === XML_ELEMENT_NODE) {
                $countByName[$child->localName] = ($countByName[$child->localName] ?? 0) + 1;
            }
        }
        foreach ($root->childNodes as $child) {
            if ($child->nodeType === XML_ELEMENT_NODE && ($countByName[$child->localName] ?? 0) > 1) {
                $entries[] = $child;
            }
        }
        if (empty($entries)) {
            $entries[] = $root;
        }
    }

    $fields = [];
    $fieldPaths = [];
    $addField = function (string $name, string $path = '') use (&$fields, &$fieldPaths): string {
        if (!in_array($name, $fields, true)) {
            $fields[] = $name;
        }
        if ($path !== '') {
            $fieldPaths[$name] = $path;
        }
        return $name;
    };

    $canonicalSuffixes = [
        'Person/Id' => 'person_id',
        'Person/Name/Family' => 'family',
        'Person/Name/Given' => 'given',
        'Person/BirthDate' => 'birth_date',
        'Person@sex' => 'sex',
        'Person/Nationality' => 'nationality_name',
        'Person/Nationality@code' => 'nationality_code',
        'Organisation/Id' => 'club_id',
        'Organisation/Name' => 'club_name',
        'Organisation/ShortName' => 'club_short',
        'Organisation/Country' => 'country_name',
        'Organisation/Country@code' => 'country_code',
        'ControlCard' => 'chip',
        'BibNumber' => 'bib',
        'Class/Name' => 'class_name',
        'Class/ShortName' => 'class_short_name',
        'StartTime' => 'start_time',
    ];

    $rows = [];
    foreach ($entries as $entry) {
        $row = [];

        $getRelativePath = function (DOMElement $node, DOMElement $rootEntry) use (&$getRelativePath): string {
            $names = [];
            $current = $node;
            while ($current && $current !== $rootEntry) {
                $names[] = $current->localName;
                $parent = $current->parentNode;
                $current = ($parent instanceof DOMElement) ? $parent : null;
            }
            $names = array_reverse($names);
            return implode('/', $names);
        };

        $visit = function (DOMElement $node, DOMElement $rootEntry) use (
            &$visit, &$row, &$canonicalSuffixes, $addField, $getRelativePath
        ): void {
            $children = [];
            foreach ($node->childNodes as $child) {
                if ($child->nodeType === XML_ELEMENT_NODE) {
                    $children[] = $child;
                }
            }

            $path = $getRelativePath($node, $rootEntry);

            if (empty($children)) {
                $value = clean_text($node->textContent);
                if ($value !== '') {
                    $key = $path;
                    if ($path === 'Id' && in_array($rootEntry->localName, ['Competitor', 'PersonEntry', 'Entry', 'Participant'], true)) {
                        $key = 'entry_id';
                    }
                    foreach ($canonicalSuffixes as $suffix => $canonicalKey) {
                        if ($path === $suffix || str_ends_with('/' . $path, '/' . $suffix)) {
                            $key = $canonicalKey;
                            break;
                        }
                    }
                    $addField($key, $path);
                    $row[$key] = $value;
                }
            }

            foreach ($node->attributes as $attribute) {
                if ($attribute->localName === 'xmlns' || str_starts_with($attribute->nodeName, 'xmlns:')) continue;
                $value = clean_text($attribute->value);
                if ($value === '') continue;

                $attributePath = $path . '@' . $attribute->localName;
                $key = $attributePath;
                foreach ($canonicalSuffixes as $suffix => $canonicalKey) {
                    if ($attributePath === $suffix || str_ends_with('/' . $attributePath, '/' . $suffix)) {
                        $key = $canonicalKey;
                        break;
                    }
                }
                $addField($key, $attributePath);
                $row[$key] = $value;
            }

            foreach ($children as $child) {
                $visit($child, $rootEntry);
            }
        };

        foreach ($entry->childNodes as $child) {
            if ($child->nodeType === XML_ELEMENT_NODE) {
                $visit($child, $entry);
            }
        }

        if (isset($row['birth_date']) && $row['birth_date'] !== '') {
            $birthDate = $row['birth_date'];
            $row['birth_year'] = strlen($birthDate) >= 4 ? substr($birthDate, 0, 4) : $birthDate;
            $birthPath = $fieldPaths['birth_date'] ?? 'BirthDate';
            $addField('birth_year', $birthPath);
        }

        if (!empty(array_filter($row, fn($v) => $v !== ''))) {
            $rows[] = $row;
        }
    }

    return ['kind' => 'xml', 'fields' => $fields, 'field_paths' => $fieldPaths, 'rows' => $rows];
}

function pairs_match(array $rowA, array $rowB, array $pairs): bool {
    if (empty($pairs)) return false;
    foreach ($pairs as $pair) {
        $fA = (string)($pair['field_a'] ?? '');
        $fB = (string)($pair['field_b'] ?? '');
        if ($fA === '' || $fB === '') return false;
        $vA = norm_text($rowA[$fA] ?? '');
        $vB = norm_text($rowB[$fB] ?? '');
        if ($vA === '' || $vB === '' || $vA !== $vB) {
            return false;
        }
    }
    return true;
}

function find_matching_secondary_rows(array $baseRow, array $secRows, array $groups, string $baseSource, string $secAlias): array {
    $matches = [];
    foreach ($secRows as $rIdx => $secRow) {
        $matchedByAnyGroup = false;
        foreach ($groups as $grp) {
            $pairs = $grp['pairs'] ?? [];
            $relevantPairs = [];
            foreach ($pairs as $p) {
                $sA = (string)($p['source_a'] ?? '');
                $sB = (string)($p['source_b'] ?? '');
                if ($sA === $baseSource && $sB === $secAlias) {
                    $relevantPairs[] = ['field_a' => $p['field_a'] ?? '', 'field_b' => $p['field_b'] ?? ''];
                } elseif ($sB === $baseSource && $sA === $secAlias) {
                    $relevantPairs[] = ['field_a' => $p['field_b'] ?? '', 'field_b' => $p['field_a'] ?? ''];
                }
            }
            if (!empty($relevantPairs) && pairs_match($baseRow, $secRow, $relevantPairs)) {
                $matchedByAnyGroup = true;
                break;
            }
        }
        if ($matchedByAnyGroup) {
            $matches[] = ['row_index' => $rIdx, 'row' => $secRow];
        }
    }
    return $matches;
}

function resolve_target_value(array $rules, array $matchedBySource): string {
    if (!is_array($rules)) return '';
    foreach ($rules as $rule) {
        if (!is_array($rule)) continue;
        $type = (string)($rule['type'] ?? 'single');

        if ($type === 'concat') {
            $sep = array_key_exists('separator', $rule) ? (string)$rule['separator'] : '-';
            $s1 = (string)($rule['source_1'] ?? '');
            $f1 = (string)($rule['field_1'] ?? '');
            $s2 = (string)($rule['source_2'] ?? '');
            $f2 = (string)($rule['field_2'] ?? '');

            $v1 = ($s1 !== '' && $f1 !== '' && isset($matchedBySource[$s1]))
                ? clean_text((string)($matchedBySource[$s1][$f1] ?? ''))
                : '';
            $v2 = ($s2 !== '' && $f2 !== '' && isset($matchedBySource[$s2]))
                ? clean_text((string)($matchedBySource[$s2][$f2] ?? ''))
                : '';

            // Les deux champs doivent être renseignés pour valider cette concaténation
            if ($v1 !== '' && $v2 !== '') {
                return $v1 . $sep . $v2;
            }
            // Sinon, on passe à la règle de priorité suivante
        } else {
            $sAlias = (string)($rule['source'] ?? '');
            $sField = (string)($rule['field'] ?? '');
            if ($sAlias !== '' && $sField !== '' && isset($matchedBySource[$sAlias])) {
                $candVal = clean_text((string)($matchedBySource[$sAlias][$sField] ?? ''));
                if ($candVal !== '') {
                    return $candVal;
                }
            }
        }
    }
    return '';
}

function render_iof_xml(array $records): string {
    $dom = new DOMDocument('1.0', 'UTF-8');
    $dom->formatOutput = true;

    $ns = 'http://www.orienteering.org/datastandard/3.0';
    $root = $dom->createElementNS($ns, 'EntryList');
    $root->setAttribute('xmlns:xsi', 'http://www.w3.org/2001/XMLSchema-instance');
    $root->setAttribute('iofVersion', '3.0');
    $root->setAttribute('creator', 'CoCoTTe');
    $dom->appendChild($root);

    $classIds = [];
    $nextClassId = 1;

    foreach ($records as $rec) {
        $family = clean_text($rec['family'] ?? '');
        $given = clean_text($rec['given'] ?? '');

        $pe = $dom->createElementNS($ns, 'PersonEntry');
        $root->appendChild($pe);

        $entryId = clean_text($rec['entry_id'] ?? '');
        if ($entryId !== '') {
            $pe->appendChild($dom->createElementNS($ns, 'Id', $entryId));
        }

        $person = $dom->createElementNS($ns, 'Person');
        $sexRaw = strtoupper(clean_text($rec['sex'] ?? ''));
        if (in_array($sexRaw, ['H', 'M'], true)) {
            $person->setAttribute('sex', 'M');
        } elseif (in_array($sexRaw, ['D', 'F'], true)) {
            $person->setAttribute('sex', 'F');
        }
        $pe->appendChild($person);

        $personId = clean_text($rec['person_id'] ?? '');
        if ($personId !== '') {
            $person->appendChild($dom->createElementNS($ns, 'Id', $personId));
        }

        if ($family !== '' || $given !== '') {
            $nameEl = $dom->createElementNS($ns, 'Name');
            if ($family !== '') {
                $nameEl->appendChild($dom->createElementNS($ns, 'Family', $family));
            }
            if ($given !== '') {
                $nameEl->appendChild($dom->createElementNS($ns, 'Given', $given));
            }
            $person->appendChild($nameEl);
        }

        $birthDateRaw = clean_text($rec['birth_date'] ?? '');
        $birthYear = preg_replace('/\D/', '', clean_text($rec['birth_year'] ?? ''));
        if ($birthDateRaw !== '') {
            $person->appendChild($dom->createElementNS($ns, 'BirthDate', $birthDateRaw));
        } elseif ($birthYear !== '') {
            $yr = substr($birthYear, 0, 4);
            $person->appendChild($dom->createElementNS($ns, 'BirthDate', $yr . '-01-01'));
        }

        $natCode = clean_text($rec['nationality_code'] ?? '');
        $natName = clean_text($rec['nationality_name'] ?? '');
        if ($natCode !== '' || $natName !== '') {
            $natEl = $dom->createElementNS($ns, 'Nationality', $natName !== '' ? $natName : $natCode);
            if ($natCode !== '') {
                $natEl->setAttribute('code', $natCode);
            }
            $person->appendChild($natEl);
        }

        $clubId = clean_text($rec['club_id'] ?? '');
        $clubName = clean_text($rec['club_name'] ?? '');
        $clubShort = clean_text($rec['club_short'] ?? '');
        $countryCode = clean_text($rec['country_code'] ?? '');
        $countryName = clean_text($rec['country_name'] ?? '');

        if ($clubId !== '' || $clubName !== '' || $clubShort !== '' || $countryCode !== '' || $countryName !== '') {
            $org = $dom->createElementNS($ns, 'Organisation');
            $org->setAttribute('type', 'Club');
            if ($clubId !== '') {
                $org->appendChild($dom->createElementNS($ns, 'Id', $clubId));
            }
            if ($clubName !== '') {
                $org->appendChild($dom->createElementNS($ns, 'Name', $clubName));
            }
            if ($clubShort !== '') {
                $org->appendChild($dom->createElementNS($ns, 'ShortName', $clubShort));
            }
            if ($countryCode !== '' || $countryName !== '') {
                $country = $dom->createElementNS($ns, 'Country', $countryName !== '' ? $countryName : $countryCode);
                if ($countryCode !== '') {
                    $country->setAttribute('code', $countryCode);
                }
                $org->appendChild($country);
            }
            $pe->appendChild($org);
        }

        $chip = clean_text($rec['chip'] ?? '');
        if ($chip !== '') {
            $pe->appendChild($dom->createElementNS($ns, 'ControlCard', $chip));
        }

        $bib = clean_text($rec['bib'] ?? '');
        if ($bib !== '') {
            $pe->appendChild($dom->createElementNS($ns, 'BibNumber', $bib));
        }

        $className = clean_text($rec['class_name'] ?? '');
        $classShortName = clean_text($rec['class_short_name'] ?? '');
        if ($className !== '' || $classShortName !== '') {
            $labelKey = $className !== '' ? $className : $classShortName;
            if (!isset($classIds[$labelKey])) {
                $classIds[$labelKey] = (string)$nextClassId++;
            }
            $classEl = $dom->createElementNS($ns, 'Class');
            $classEl->appendChild($dom->createElementNS($ns, 'Id', $classIds[$labelKey]));
            if ($className !== '') {
                $classEl->appendChild($dom->createElementNS($ns, 'Name', $className));
            }
            if ($classShortName !== '') {
                $classEl->appendChild($dom->createElementNS($ns, 'ShortName', $classShortName));
            }
            $pe->appendChild($classEl);
        }

        $startTime = clean_text($rec['start_time'] ?? '');
        if ($startTime !== '') {
            $pe->appendChild($dom->createElementNS($ns, 'StartTime', $startTime));
        }

        // Champs IOF additionnels personnalisés éventuels
        foreach ($rec as $k => $v) {
            if (!in_array($k, [
                'family', 'given', 'sex', 'birth_year', 'birth_date',
                'person_id', 'entry_id', 'nationality_code', 'nationality_name',
                'club_id', 'club_name', 'club_short', 'country_code', 'country_name',
                'chip', 'bib', 'class_name', 'class_short_name', 'start_time'
            ], true) && clean_text((string)$v) !== '') {
                $tagName = preg_replace('/[^a-zA-Z0-9_-]/', '_', (string)$k);
                if ($tagName !== '') {
                    $pe->appendChild($dom->createElementNS($ns, $tagName, clean_text((string)$v)));
                }
            }
        }
    }

    return (string)$dom->saveXML();
}

$palette = [
    ['bg' => '#eff6ff', 'border' => '#3b82f6', 'text' => '#1e3a8a', 'badge' => '#dbeafe'],
    ['bg' => '#ecfdf5', 'border' => '#10b981', 'text' => '#065f46', 'badge' => '#d1fae5'],
    ['bg' => '#fdf4ff', 'border' => '#c026d3', 'text' => '#701a75', 'badge' => '#fae8ff'],
    ['bg' => '#fff7ed', 'border' => '#f97316', 'text' => '#7c2d12', 'badge' => '#ffedd5'],
    ['bg' => '#fefce8', 'border' => '#eab308', 'text' => '#713f12', 'badge' => '#fef9c3'],
    ['bg' => '#f0f9ff', 'border' => '#0284c7', 'text' => '#0c4a6e', 'badge' => '#e0f2fe'],
];

if (!isset($_SESSION['sources'])) {
    $_SESSION['sources'] = [];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_GET['action'])) {
    header('Content-Type: application/json; charset=utf-8');
    $action = (string)$_GET['action'];

    try {
        if ($action === 'upload') {
            if (empty($_FILES['files'])) {
                throw new RuntimeException("Aucun fichier reçu (vérifiez post_max_size).");
            }
            $names = $_FILES['files']['name'];
            $tmpNames = $_FILES['files']['tmp_name'];
            $errors = $_FILES['files']['error'];

            for ($i = 0; $i < count($names); $i++) {
                if ($errors[$i] !== UPLOAD_ERR_OK) {
                    throw new RuntimeException("Erreur d'upload (code {$errors[$i]}) sur " . $names[$i]);
                }
                $origName = (string)$names[$i];
                $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
                $stem = preg_replace('/[^a-zA-Z0-9_-]+/', '_', pathinfo($origName, PATHINFO_FILENAME)) ?: 'source';
                $alias = $stem;
                $n = 2;
                while (isset($_SESSION['sources'][$alias])) {
                    $alias = $stem . '_' . $n++;
                }

                if ($ext === 'csv') {
                    $parsed = parse_csv_source($tmpNames[$i]);
                } elseif ($ext === 'xml') {
                    $parsed = parse_xml_source($tmpNames[$i]);
                } else {
                    throw new RuntimeException("Format non supporté pour {$origName} (.csv ou .xml uniquement).");
                }

                $colorIdx = count($_SESSION['sources']) % count($palette);
                $_SESSION['sources'][$alias] = [
                    'alias' => $alias,
                    'filename' => $origName,
                    'kind' => $parsed['kind'],
                    'color' => $palette[$colorIdx],
                    'fields' => $parsed['fields'],
                    'field_paths' => $parsed['field_paths'] ?? [],
                    'rows' => $parsed['rows'],
                ];
            }

            echo json_encode(['ok' => true, 'sources' => $_SESSION['sources']], JSON_THROW_ON_ERROR);
            exit;
        }

        if ($action === 'reset') {
            $_SESSION['sources'] = [];
            unset($_SESSION['pending_analysis']);
            echo json_encode(['ok' => true], JSON_THROW_ON_ERROR);
            exit;
        }

        if ($action === 'analyze') {
            $payload = json_decode((string)file_get_contents('php://input'), true, 512, JSON_THROW_ON_ERROR);
            $baseSource = (string)($payload['base_source'] ?? '');
            $linkGroups = $payload['link_groups'] ?? [];
            $mappings = $payload['mappings'] ?? [];
            $includeUnmatched = (bool)($payload['include_unmatched'] ?? true);

            if (!isset($_SESSION['sources'][$baseSource])) {
                throw new RuntimeException("Fichier pivot invalide.");
            }

            $baseRows = $_SESSION['sources'][$baseSource]['rows'];
            $secondaryAliases = array_values(array_filter(
                array_keys($_SESSION['sources']),
                fn($a) => $a !== $baseSource
            ));

            $resolvedRows = [];
            $missingItems = [];
            $ambiguities = [];
            $ambigMap = [];

            foreach ($baseRows as $bIdx => $baseRow) {
                $matchedBySource = [$baseSource => $baseRow];
                $rowMissingSources = [];
                $rowAmbigRefs = [];

                foreach ($secondaryAliases as $secAlias) {
                    $secRows = $_SESSION['sources'][$secAlias]['rows'];
                    $candidates = find_matching_secondary_rows($baseRow, $secRows, $linkGroups, $baseSource, $secAlias);

                    if (count($candidates) === 0) {
                        $rowMissingSources[] = $secAlias;
                    } elseif (count($candidates) === 1) {
                        $matchedBySource[$secAlias] = $candidates[0]['row'];
                    } else {
                        $candSignature = md5(json_encode(array_map(fn($c) => $c['row'], $candidates)));
                        $ambigKey = $secAlias . '::' . $bIdx . '::' . $candSignature;
                        if (!isset($ambigMap[$ambigKey])) {
                            $ambigId = 'amb_' . count($ambiguities);
                            $ambigMap[$ambigKey] = $ambigId;
                            $ambiguities[] = [
                                'id' => $ambigId,
                                'sec_source' => $secAlias,
                                'base_line' => $bIdx + 2,
                                'base_sample' => $baseRow,
                                'candidates' => array_map(fn($c) => $c['row'], $candidates),
                            ];
                        }
                        $rowAmbigRefs[$secAlias] = $ambigMap[$ambigKey];
                    }
                }

                $rec = [];
                foreach ($mappings as $targetKey => $rules) {
                    $rec[$targetKey] = resolve_target_value($rules, $matchedBySource);
                }

                $entryObj = [
                    'base_line' => $bIdx + 2,
                    'record' => $rec,
                    'matched_by_source' => $matchedBySource,
                    'missing_sources' => $rowMissingSources,
                    'ambig_refs' => $rowAmbigRefs,
                    'include_unmatched' => $includeUnmatched,
                ];

                if (!empty($rowMissingSources)) {
                    $missingItems[] = [
                        'base_line' => $bIdx + 2,
                        'label' => trim(($rec['family'] ?? '') . ' ' . ($rec['given'] ?? '')) ?: ('Ligne ' . ($bIdx + 2)),
                        'missing_sources' => $rowMissingSources,
                    ];
                }

                $resolvedRows[] = $entryObj;
            }

            $_SESSION['pending_analysis'] = [
                'mappings' => $mappings,
                'entries' => $resolvedRows,
                'ambiguities' => $ambiguities,
                'missing' => $missingItems,
            ];

            echo json_encode([
                'ok' => true,
                'total_base' => count($baseRows),
                'missing' => $missingItems,
                'ambiguities' => $ambiguities,
            ], JSON_THROW_ON_ERROR);
            exit;
        }

        if ($action === 'export_xml') {
            $payload = json_decode((string)file_get_contents('php://input'), true, 512, JSON_THROW_ON_ERROR);
            $choices = $payload['ambiguity_choices'] ?? [];
            $dropMissingRows = (bool)($payload['drop_missing_rows'] ?? false);

            $pending = $_SESSION['pending_analysis'] ?? null;
            if (!$pending) {
                throw new RuntimeException("Aucune analyse en cours. Lancez d'abord la préparation.");
            }

            $mappings = $payload['mappings'] ?? $pending['mappings'];
            $finalRecords = [];

            foreach ($pending['entries'] as $entry) {
                if ($dropMissingRows && !empty($entry['missing_sources'])) {
                    continue;
                }
                if (!$entry['include_unmatched'] && !empty($entry['missing_sources'])) {
                    continue;
                }

                $matched = $entry['matched_by_source'];
                $skipRow = false;

                foreach ($entry['ambig_refs'] as $secAlias => $ambId) {
                    if (!array_key_exists($ambId, $choices)) {
                        throw new RuntimeException("Veuillez choisir un candidat pour toutes les correspondances multiples.");
                    }
                    $chosenIdx = (int)$choices[$ambId];
                    if ($chosenIdx < 0) {
                        $skipRow = true;
                        break;
                    }
                    $ambObj = null;
                    foreach ($pending['ambiguities'] as $a) {
                        if ($a['id'] === $ambId) {
                            $ambObj = $a;
                            break;
                        }
                    }
                    if ($ambObj && isset($ambObj['candidates'][$chosenIdx])) {
                        $matched[$secAlias] = $ambObj['candidates'][$chosenIdx];
                    }
                }

                if ($skipRow) continue;

                $rec = [];
                foreach ($mappings as $targetKey => $rules) {
                    $rec[$targetKey] = resolve_target_value($rules, $matched);
                }

                $finalRecords[] = $rec;
            }

            $xmlContent = render_iof_xml($finalRecords);

            echo json_encode([
                'ok' => true,
                'exported_count' => count($finalRecords),
                'xml' => $xmlContent,
            ], JSON_THROW_ON_ERROR);
            exit;
        }
    } catch (Throwable $e) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
        exit;
    }
}

$defaultTargetFields = [
    ['key' => 'person_id', 'label' => 'ID Licencié / Personne (Person/Id)'],
    ['key' => 'family', 'label' => 'Nom de famille (Person/Name/Family)'],
    ['key' => 'given', 'label' => 'Prénom (Person/Name/Given)'],
    ['key' => 'sex', 'label' => 'Sexe (Person@sex)'],
    ['key' => 'birth_year', 'label' => 'Année de naissance (Person/BirthDate)'],
    ['key' => 'club_name', 'label' => 'Club Nom (Organisation/Name)'],
    ['key' => 'club_id', 'label' => 'Club ID (Organisation/Id)'],
    ['key' => 'club_short', 'label' => 'Club Nom court (Organisation/ShortName)'],
    ['key' => 'country_code', 'label' => 'Pays code ISO (Organisation/Country@code)'],
    ['key' => 'country_name', 'label' => 'Pays nom (Organisation/Country)'],
    ['key' => 'chip', 'label' => 'Puce (ControlCard)'],
    ['key' => 'class_name', 'label' => 'Catégorie (Class/Name)'],
    ['key' => 'start_time', 'label' => 'Heure de départ (StartTime)'],
];

$iofCatalog = [
    ['key' => 'entry_id', 'label' => 'ID Inscription (PersonEntry/Id)'],
    ['key' => 'bib', 'label' => 'Dossard (BibNumber)'],
    ['key' => 'birth_date', 'label' => 'Date de naissance complète (Person/BirthDate)'],
    ['key' => 'class_short_name', 'label' => 'Catégorie courte (Class/ShortName)'],
    ['key' => 'nationality_code', 'label' => 'Nationalité code (Person/Nationality@code)'],
    ['key' => 'nationality_name', 'label' => 'Nationalité nom (Person/Nationality)'],
];
?>
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<title>IOF-XML Studio</title>
<style>
  * { box-sizing: border-box; }
  body { font-family: system-ui, -apple-system, sans-serif; margin: 0; background: #f3f5f8; color: #1e293b; }
  header { background: #0f172a; color: #fff; padding: 14px 20px; display: flex; justify-content: space-between; align-items: center; }
  header h1 { font-size: 18px; margin: 0; }
  .toolbar { background: #fff; border-bottom: 1px solid #cbd5e1; padding: 12px 20px; display: flex; flex-wrap: wrap; gap: 12px; align-items: center; }
  button { background: #2563eb; color: #fff; border: none; border-radius: 6px; padding: 7px 12px; cursor: pointer; font-weight: 600; font-size: 13px; }
  button:hover { background: #1d4ed8; }
  button.secondary { background: #e2e8f0; color: #0f172a; }
  button.secondary:hover { background: #cbd5e1; }
  button.success { background: #059669; }
  button.success:hover { background: #047857; }
  button.small { padding: 3px 8px; font-size: 11px; }
  select, input[type="text"], input[type="checkbox"] { cursor: pointer; }
  select, input[type="text"] { padding: 5px 8px; border-radius: 6px; border: 1px solid #94a3b8; background: #fff; font-size: 12px; }
  input[type="text"] { cursor: text; }
  .grid { display: grid; grid-template-columns: 270px 360px 1fr; gap: 14px; padding: 14px 20px; }
  .panel { background: #fff; border: 1px solid #cbd5e1; border-radius: 8px; padding: 12px; }
  .panel h2 { font-size: 14px; margin: 0 0 10px 0; padding-bottom: 6px; border-bottom: 1px solid #e2e8f0; display: flex; justify-content: space-between; align-items: center; gap: 6px; }
  .source-item { padding: 7px 10px; border-radius: 6px; border-left: 5px solid #94a3b8; border-top: 1px solid #e2e8f0; border-right: 1px solid #e2e8f0; border-bottom: 1px solid #e2e8f0; margin-bottom: 6px; cursor: pointer; font-size: 13px; }
  .source-item.active { outline: 2px solid #0f172a; font-weight: 700; }
  .field-chip { display: inline-block; border-width: 1px; border-style: solid; border-radius: 5px; padding: 5px 8px; margin: 3px; font-size: 12px; cursor: grab; user-select: none; font-weight: 500; }
  .field-chip:active { cursor: grabbing; }
  .link-group { border: 1px solid #cbd5e1; border-radius: 8px; padding: 10px; margin-bottom: 12px; background: #f8fafc; }
  .link-group-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 8px; font-weight: 700; font-size: 13px; }
  .pair-box { border: 1px dashed #64748b; border-radius: 6px; padding: 8px; margin-bottom: 8px; background: #fff; }
  .pair-box.over { border-color: #2563eb; background: #eff6ff; }
  .pair-slots { display: flex; align-items: center; gap: 6px; flex-wrap: wrap; font-size: 12px; }
  .eq-sign { font-weight: 800; color: #2563eb; font-size: 15px; }
  .target-row { border: 1px solid #e2e8f0; border-radius: 6px; padding: 8px 10px; margin-bottom: 8px; background: #fafafa; }
  .target-row.over { border-color: #2563eb; background: #eff6ff; }
  .target-header { display: flex; justify-content: space-between; align-items: center; gap: 8px; font-weight: 600; font-size: 13px; margin-bottom: 6px; }
  .prio-list { display: flex; flex-wrap: wrap; gap: 6px; min-height: 26px; align-items: center; }
  .prio-badge { border-width: 1px; border-style: solid; border-radius: 4px; padding: 4px 7px; font-size: 12px; display: inline-flex; align-items: center; gap: 5px; font-weight: 500; flex-wrap: wrap; }
  .prio-badge button { padding: 1px 5px; font-size: 11px; background: #fff; color: #1e293b; border: 1px solid #cbd5e1; }
  .concat-controls { display: inline-flex; align-items: center; gap: 4px; flex-wrap: wrap; }
  .report-section { margin: 0 20px 20px 20px; background: #fff; border: 1px solid #cbd5e1; border-radius: 8px; padding: 14px; }
  .ambig-card { border: 1px solid #f59e0b; background: #fffbeb; border-radius: 6px; padding: 10px; margin-bottom: 10px; }
  .cand-opt { display: block; padding: 5px 8px; background: #fff; border: 1px solid #e2e8f0; border-radius: 4px; margin: 4px 0; font-size: 12px; cursor: pointer; }
  .missing-list { background: #fef2f2; border: 1px solid #fca5a5; color: #991b1b; border-radius: 6px; padding: 10px; font-size: 13px; max-height: 200px; overflow: auto; }
  textarea { width: 100%; height: 220px; font-family: monospace; font-size: 12px; margin-top: 8px; padding: 8px; border-radius: 6px; border: 1px solid #cbd5e1; }
  .hint { font-size: 12px; color: #475569; margin-bottom: 8px; }
</style>
</head>
<body>
<header>
  <h1>IOF-XML Studio</h1>
  <span style="font-size:13px;opacity:0.85;">v1.0.0</span>
</header>

<div class="toolbar">
  <input type="file" id="fileInput" multiple accept=".xml,.csv" style="display:none">
  <button type="button" onclick="document.getElementById('fileInput').click()">+ Importer XML / CSV</button>
  <button type="button" class="secondary" onclick="resetAll()">Réinitialiser</button>

</div>

<div class="grid">
  <div class="panel">
    <h2>1. Sources</h2>
    <div id="sourcesList"></div>

    <BR>
    <h2>Fichier pivot :</h2>
        <select id="baseSourceSelect" onchange="autoSuggest()">
        <option value="">-- Importer des fichiers --</option>
        </select>
    </label>
    <label style="font-size:10px;">
        <input type="checkbox" id="includeUnmatched" checked>
        Conserver les lignes sans correspondance dans les fichiers liés
    </label>

 

    <h2 style="margin-top:14px;">Champs</h2>
    <div id="fieldsPool"></div>

  </div>

  <div class="panel">
    <h2>
      <span>2. Groupes de liaisons</span>
      <button type="button" class="secondary small" onclick="addLinkGroup()">+ Groupe</button>
    </h2>
    <div class="hint">
      Dans un groupe, <strong>toutes les paires</strong> (<code>Champ A = Champ B</code>) doivent correspondre.
    </div>
    <div id="linkGroupsList"></div>
  </div>

  <div class="panel">
    <h2>
      <span>3. Champs cibles IOF-XML & Priorités</span>
      <span style="display:flex;gap:4px;align-items:center;">
        <select id="iofCatalogSelect"></select>
        <button type="button" class="secondary small" onclick="addCatalogField()">+ Ajouter champ IOF</button>
        <button type="button" class="secondary small" onclick="addCustomField()">+ Champ perso</button>
      </span>
    </h2>
    <div class="hint">
      Glissez un champ coloré pour l'ajouter en priorité, ou cliquez <code>+ Concat</code> pour combiner deux champs (séparateur <code>-</code> par défaut).
    </div>
    <div id="targetsList"></div>
  </div>
</div>
<BR>
<button type="button" class="success" style="display: block; margin: 0 auto;" onclick="analyzeAndPrepare()">Préparer / Vérifier l'export</button>
<BR>
<div class="report-section" id="reportSection" style="display:none;">
  <h2>4. Contrôle des correspondances, anomalies & Export XML</h2>
  <div id="missingBox"></div>
  <div id="ambiguitiesBox" style="margin-top:12px;"></div>
  <div style="margin-top:12px; display:flex; gap:10px; align-items:center;">
    <label style="font-size:13px;">
      <input type="checkbox" id="dropMissingRows">
      Exclure de l'export final les lignes du fichier pivot absentes d'un fichier lié
    </label>
    <button type="button" class="success" onclick="generateFinalXml()">Générer et télécharger IOF XML</button>
  </div>
  <div id="xmlOutputBox" style="display:none; margin-top:12px;">
    <a id="downloadXmlLink" download="iofxml_output.xml"><button type="button">Télécharger iofxml_output.xml</button></a>
    <textarea id="xmlPreview" readonly></textarea>
  </div>
</div>

<script>
const DEFAULT_TARGET_FIELDS = <?= json_encode($defaultTargetFields, JSON_UNESCAPED_UNICODE) ?>;
const IOF_CATALOG = <?= json_encode($iofCatalog, JSON_UNESCAPED_UNICODE) ?>;
const DEFAULT_COLOR = { bg: '#f1f5f9', border: '#94a3b8', text: '#1e293b', badge: '#e2e8f0' };

let state = {
  sources: <?= json_encode($_SESSION['sources'], JSON_UNESCAPED_UNICODE) ?>,
  selectedSource: null,
  linkGroups: [],
  targetDefs: [...DEFAULT_TARGET_FIELDS],
  mappings: Object.fromEntries(DEFAULT_TARGET_FIELDS.map(t => [t.key, []])),
  dragData: null,
  lastAnalysis: null,
};

function getAvailableCatalogFields() {
  const catalog = [...DEFAULT_TARGET_FIELDS, ...IOF_CATALOG];
  return catalog.filter((item, index) =>
    catalog.findIndex(candidate => candidate.key === item.key) === index
    && !state.targetDefs.some(target => target.key === item.key)
  );
}

function syncIofCatalogSelect() {
  const sel = document.getElementById('iofCatalogSelect');
  const available = getAvailableCatalogFields();
  sel.innerHTML = '';

  if (available.length === 0) {
    sel.disabled = true;
    const opt = document.createElement('option');
    opt.textContent = 'Tous les champs sont déjà ajoutés';
    sel.appendChild(opt);
    return;
  }

  sel.disabled = false;
  for (const item of available) {
    const opt = document.createElement('option');
    opt.value = item.key;
    opt.textContent = item.label;
    sel.appendChild(opt);
  }
}

function addCatalogField() {
  const sel = document.getElementById('iofCatalogSelect');
  const key = sel.value;
  const info = getAvailableCatalogFields().find(i => i.key === key);
  if (!info) return;
  if (!state.targetDefs.some(t => t.key === key)) {
    state.targetDefs.push({ key: info.key, label: info.label });
  }
  if (!state.mappings[key]) state.mappings[key] = [];
  renderTargets();
}

function addCustomField() {
  const rawKey = prompt("Nom technique du champ IOF à ajouter (ex: bib, person_id, entry_id) :");
  if (!rawKey) return;
  const key = rawKey.trim().toLowerCase().replace(/[^a-z0-9_-]+/g, '_');
  if (!key) return;
  if (!state.targetDefs.some(t => t.key === key)) {
    state.targetDefs.push({ key, label: `${key} (IOF personnalisé)` });
  }
  if (!state.mappings[key]) state.mappings[key] = [];
  renderTargets();
}

function getSourceColor(alias) {
  return state.sources[alias]?.color || DEFAULT_COLOR;
}

function styleWithSourceColor(el, alias, isSourceItem = false) {
  const c = getSourceColor(alias);
  el.style.backgroundColor = c.bg;
  el.style.borderColor = c.border;
  el.style.color = c.text;
  if (isSourceItem) {
    el.style.borderLeftColor = c.border;
  }
}

document.getElementById('fileInput').addEventListener('change', async (e) => {
  const files = e.target.files;
  if (!files || !files.length) return;
  const fd = new FormData();
  for (const f of files) fd.append('files[]', f);
  const res = await fetch('?action=upload', { method: 'POST', body: fd });
  const data = await res.json();
  if (!data.ok) { alert(data.error); return; }
  state.sources = data.sources;
  const aliases = Object.keys(state.sources);
  if (!state.selectedSource && aliases.length) state.selectedSource = aliases[0];
  syncBaseSelect();
  autoSuggest();
  renderAll();
  e.target.value = '';
});

function syncBaseSelect() {
  const sel = document.getElementById('baseSourceSelect');
  const prev = sel.value;
  sel.innerHTML = '';
  const aliases = Object.keys(state.sources);
  if (!aliases.length) {
    sel.innerHTML = '<option value="">-- Importer des fichiers --</option>';
    return;
  }
  for (const a of aliases) {
    const opt = document.createElement('option');
    opt.value = a;
    opt.textContent = `${a} (${state.sources[a].rows.length} lignes)`;
    sel.appendChild(opt);
  }
  sel.value = (prev && state.sources[prev]) ? prev : aliases[0];
}

function addLinkGroup() {
  const aliases = Object.keys(state.sources);
  const sA = document.getElementById('baseSourceSelect').value || aliases[0] || '';
  const sB = aliases.find(a => a !== sA) || sA;
  const fA = state.sources[sA]?.fields?.[0] || '';
  const fB = state.sources[sB]?.fields?.[0] || '';
  state.linkGroups.push({
    id: 'grp_' + Date.now() + '_' + Math.random().toString(36).slice(2, 6),
    pairs: [{ source_a: sA, field_a: fA, source_b: sB, field_b: fB }],
  });
  renderLinkGroups();
}

function addPairToGroup(gIdx) {
  const grp = state.linkGroups[gIdx];
  if (!grp) return;
  const aliases = Object.keys(state.sources);
  const sA = document.getElementById('baseSourceSelect').value || aliases[0] || '';
  const sB = aliases.find(a => a !== sA) || sA;
  const fA = state.sources[sA]?.fields?.[0] || '';
  const fB = state.sources[sB]?.fields?.[0] || '';
  grp.pairs.push({ source_a: sA, field_a: fA, source_b: sB, field_b: fB });
  renderLinkGroups();
}

function autoSuggest() {
  const base = document.getElementById('baseSourceSelect').value;
  const aliases = [base, ...Object.keys(state.sources).filter(a => a !== base)].filter(Boolean);

  if (state.linkGroups.length === 0 && aliases.length >= 2) {
    const sec = aliases[1];
    const fBase = state.sources[base]?.fields || [];
    const fSec = state.sources[sec]?.fields || [];
    const lBase = Object.fromEntries(fBase.map(f => [f.toLowerCase(), f]));
    const lSec = Object.fromEntries(fSec.map(f => [f.toLowerCase(), f]));

    const nomA = lBase['nom'] || lBase['family'] || lBase['surname'] || '';
    const nomB = lSec['family'] || lSec['nom'] || lSec['surname'] || '';
    const preA = lBase['prénom'] || lBase['prenom'] || lBase['given'] || lBase['first name'] || '';
    const preB = lSec['given'] || lSec['prénom'] || lSec['prenom'] || lSec['first name'] || '';

    const pairs = [];
    if (nomA && nomB) pairs.push({ source_a: base, field_a: nomA, source_b: sec, field_b: nomB });
    if (preA && preB) pairs.push({ source_a: base, field_a: preA, source_b: sec, field_b: preB });
    if (!pairs.length && fBase[0] && fSec[0]) {
      pairs.push({ source_a: base, field_a: fBase[0], source_b: sec, field_b: fSec[0] });
    }
    state.linkGroups.push({ id: 'grp_default', pairs });
  }

  const hints = {
    family: ['nom', 'family', 'surname'],
    given: ['prénom', 'prenom', 'given', 'first name'],
    sex: ['sexe', 'sex', 's'],
    birth_year: ['année', 'annee', 'yb', 'birth_year'],
    club_name: ['club', 'club_name', 'cl name'],
    club_id: ['club_id', 'club no.'],
    club_short: ['club_short', 'short'],
    country_code: ['country_code', 'nat'],
    country_name: ['country_name'],
    chip: ['puce', 'chip', 'controlcard'],
    class_name: ['catégorie', 'categorie', 'parcours', 'class_name'],
    start_time: ['heure', 'départ', 'depart', 'start', 'start_time'],
    person_id: ['person_id', 'licence', 'id'],
  };

  for (const alias of aliases) {
    const fields = state.sources[alias]?.fields || [];
    const lower = Object.fromEntries(fields.map(f => [f.toLowerCase(), f]));
    for (const [tKey, hList] of Object.entries(hints)) {
      if (!state.mappings[tKey]) continue;
      for (const h of hList) {
        if (lower[h]) {
          const item = { type: 'single', source: alias, field: lower[h] };
          if (!state.mappings[tKey].some(x => x.type === 'single' && x.source === item.source && x.field === item.field)) {
            state.mappings[tKey].push(item);
          }
          break;
        }
      }
    }
  }
  renderAll();
}

function addConcatRule(targetKey) {
  const aliases = Object.keys(state.sources);
  if (!aliases.length) { alert("Importez d'abord au moins un fichier."); return; }
  const s1 = document.getElementById('baseSourceSelect').value || aliases[0];
  const s2 = aliases.find(a => a !== s1) || s1;
  const f1 = state.sources[s1]?.fields?.[0] || '';
  const f2 = state.sources[s2]?.fields?.[0] || '';

  if (!state.mappings[targetKey]) state.mappings[targetKey] = [];
  state.mappings[targetKey].push({
    type: 'concat',
    source_1: s1,
    field_1: f1,
    separator: '-',
    source_2: s2,
    field_2: f2,
  });
  renderTargets();
}

function renderAll() {
  renderSourcesAndFields();
  renderLinkGroups();
  renderTargets();
}

function renderSourcesAndFields() {
  const sBox = document.getElementById('sourcesList');
  sBox.innerHTML = '';
  const aliases = Object.keys(state.sources);
  for (const a of aliases) {
    const div = document.createElement('div');
    div.className = 'source-item' + (a === state.selectedSource ? ' active' : '');
    styleWithSourceColor(div, a, true);
    div.textContent = `${a} (${state.sources[a].kind.toUpperCase()} • ${state.sources[a].rows.length} l.)`;
    div.onclick = () => { state.selectedSource = a; renderSourcesAndFields(); };
    sBox.appendChild(div);
  }

  const fPool = document.getElementById('fieldsPool');
  fPool.innerHTML = '';
  const src = state.sources[state.selectedSource];
  if (!src) return;
  for (const f of src.fields) {
    const chip = document.createElement('span');
    chip.className = 'field-chip';
    chip.draggable = true;
    styleWithSourceColor(chip, src.alias, false);
    chip.textContent = src.field_paths?.[f] || f;
    chip.title = src.field_paths?.[f] || f;
    chip.ondragstart = () => { state.dragData = { source: src.alias, field: f }; };
    fPool.appendChild(chip);
  }
}

function buildFieldPicker(currentSource, currentField, onChange) {
  const wrap = document.createElement('div');
  wrap.style.display = 'inline-flex';
  wrap.style.flexDirection = 'column';
  wrap.style.gap = '3px';

  const selSrc = document.createElement('select');
  for (const a of Object.keys(state.sources)) {
    const opt = document.createElement('option');
    opt.value = a;
    opt.textContent = a;
    if (a === currentSource) opt.selected = true;
    selSrc.appendChild(opt);
  }
  styleWithSourceColor(selSrc, currentSource, false);

  const selFld = document.createElement('select');
  const fields = state.sources[currentSource]?.fields || [];
  for (const f of fields) {
    const opt = document.createElement('option');
    opt.value = f;
    opt.textContent = state.sources[currentSource]?.field_paths?.[f] || f;
    if (f === currentField) opt.selected = true;
    selFld.appendChild(opt);
  }

  selSrc.onchange = () => {
    const nextFields = state.sources[selSrc.value]?.fields || [];
    onChange(selSrc.value, nextFields[0] || '');
  };
  selFld.onchange = () => onChange(selSrc.value, selFld.value);

  wrap.appendChild(selSrc);
  wrap.appendChild(selFld);
  return wrap;
}

function renderLinkGroups() {
  const container = document.getElementById('linkGroupsList');
  container.innerHTML = '';

  state.linkGroups.forEach((grp, gIdx) => {
    const gDiv = document.createElement('div');
    gDiv.className = 'link-group';

    const hdr = document.createElement('div');
    hdr.className = 'link-group-header';
    hdr.innerHTML = `<span>Groupe #${gIdx + 1} (toutes les paires doivent matcher)</span>`;

    const actions = document.createElement('div');
    actions.style.display = 'flex';
    actions.style.gap = '4px';

    const addPairBtn = document.createElement('button');
    addPairBtn.type = 'button';
    addPairBtn.className = 'secondary small';
    addPairBtn.textContent = '+ Paire';
    addPairBtn.onclick = () => addPairToGroup(gIdx);

    const delGrpBtn = document.createElement('button');
    delGrpBtn.type = 'button';
    delGrpBtn.className = 'secondary small';
    delGrpBtn.textContent = '×';
    delGrpBtn.onclick = () => { state.linkGroups.splice(gIdx, 1); renderLinkGroups(); };

    actions.appendChild(addPairBtn);
    actions.appendChild(delGrpBtn);
    hdr.appendChild(actions);
    gDiv.appendChild(hdr);

    grp.pairs.forEach((pair, pIdx) => {
      const pBox = document.createElement('div');
      pBox.className = 'pair-box';

      const slots = document.createElement('div');
      slots.className = 'pair-slots';

      const leftPicker = buildFieldPicker(pair.source_a, pair.field_a, (s, f) => {
        pair.source_a = s; pair.field_a = f; renderLinkGroups();
      });
      const eq = document.createElement('span');
      eq.className = 'eq-sign';
      eq.textContent = '=';

      const rightPicker = buildFieldPicker(pair.source_b, pair.field_b, (s, f) => {
        pair.source_b = s; pair.field_b = f; renderLinkGroups();
      });

      const delPair = document.createElement('button');
      delPair.type = 'button';
      delPair.className = 'secondary small';
      delPair.textContent = '×';
      delPair.onclick = () => { grp.pairs.splice(pIdx, 1); renderLinkGroups(); };

      leftPicker.ondragover = (e) => { e.preventDefault(); pBox.classList.add('over'); };
      leftPicker.ondragleave = () => pBox.classList.remove('over');
      leftPicker.ondrop = (e) => {
        e.preventDefault(); pBox.classList.remove('over');
        if (state.dragData) { pair.source_a = state.dragData.source; pair.field_a = state.dragData.field; state.dragData = null; renderLinkGroups(); }
      };

      rightPicker.ondragover = (e) => { e.preventDefault(); pBox.classList.add('over'); };
      rightPicker.ondragleave = () => pBox.classList.remove('over');
      rightPicker.ondrop = (e) => {
        e.preventDefault(); pBox.classList.remove('over');
        if (state.dragData) { pair.source_b = state.dragData.source; pair.field_b = state.dragData.field; state.dragData = null; renderLinkGroups(); }
      };

      slots.appendChild(leftPicker);
      slots.appendChild(eq);
      slots.appendChild(rightPicker);
      slots.appendChild(delPair);
      pBox.appendChild(slots);
      gDiv.appendChild(pBox);
    });

    container.appendChild(gDiv);
  });
}

function renderTargets() {
  syncIofCatalogSelect();
  const tList = document.getElementById('targetsList');
  tList.innerHTML = '';

  for (const tf of state.targetDefs) {
    if (!state.mappings[tf.key]) state.mappings[tf.key] = [];
    const items = state.mappings[tf.key];

    const row = document.createElement('div');
    row.className = 'target-row';
    row.ondragover = (e) => { e.preventDefault(); row.classList.add('over'); };
    row.ondragleave = () => row.classList.remove('over');
    row.ondrop = (e) => {
      e.preventDefault();
      row.classList.remove('over');
      if (!state.dragData) return;
      const { source, field } = state.dragData;
      const item = { type: 'single', source, field };
      if (!items.some(m => m.type === 'single' && m.source === source && m.field === field)) {
        items.push(item);
        renderTargets();
      }
      state.dragData = null;
    };

    const hdr = document.createElement('div');
    hdr.className = 'target-header';
    const titleSpan = document.createElement('span');
    titleSpan.textContent = `${tf.label} [${tf.key}]`;

    const hdrActions = document.createElement('span');
    hdrActions.style.display = 'inline-flex';
    hdrActions.style.gap = '4px';

    const concatBtn = document.createElement('button');
    concatBtn.type = 'button';
    concatBtn.className = 'secondary small';
    concatBtn.textContent = '+ Concat';
    concatBtn.onclick = () => addConcatRule(tf.key);

    hdrActions.appendChild(concatBtn);

    const remTargetBtn = document.createElement('button');
    remTargetBtn.type = 'button';
    remTargetBtn.className = 'secondary small';
    remTargetBtn.textContent = '×';
    remTargetBtn.title = 'Supprimer ce champ cible';
    remTargetBtn.onclick = () => {
      state.targetDefs = state.targetDefs.filter(x => x.key !== tf.key);
      delete state.mappings[tf.key];
      renderTargets();
    };
    hdrActions.appendChild(remTargetBtn);

    hdr.appendChild(titleSpan);
    hdr.appendChild(hdrActions);
    row.appendChild(hdr);

    const pList = document.createElement('div');
    pList.className = 'prio-list';

    items.forEach((m, idx) => {
      const badge = document.createElement('span');
      badge.className = 'prio-badge';

      if (m.type === 'concat') {
        badge.style.backgroundColor = '#eef2ff';
        badge.style.borderColor = '#6366f1';
        badge.style.color = '#1e1b4b';

        const lbl = document.createElement('span');
        lbl.textContent = `#${idx + 1} Concat :`;
        badge.appendChild(lbl);

        const p1 = buildFieldPicker(m.source_1, m.field_1, (s, f) => {
          m.source_1 = s; m.field_1 = f; renderTargets();
        });
        const sepInput = document.createElement('input');
        sepInput.type = 'text';
        sepInput.value = m.separator ?? '-';
        sepInput.style.width = '42px';
        sepInput.style.textAlign = 'center';
        sepInput.title = 'Séparateur (défaut : -)';
        sepInput.onchange = () => { m.separator = sepInput.value; };

        const p2 = buildFieldPicker(m.source_2, m.field_2, (s, f) => {
          m.source_2 = s; m.field_2 = f; renderTargets();
        });

        badge.appendChild(p1);
        badge.appendChild(sepInput);
        badge.appendChild(p2);
      } else {
        styleWithSourceColor(badge, m.source, false);
        const txt = document.createElement('span');
        txt.innerHTML = `#${idx + 1} <strong>${m.source}</strong>.${m.field}`;
        badge.appendChild(txt);
      }

      if (idx > 0) {
        const up = document.createElement('button');
        up.type = 'button';
        up.textContent = '↑';
        up.onclick = () => { [items[idx - 1], items[idx]] = [items[idx], items[idx - 1]]; renderTargets(); };
        badge.appendChild(up);
      }
      if (idx < items.length - 1) {
        const dn = document.createElement('button');
        dn.type = 'button';
        dn.textContent = '↓';
        dn.onclick = () => { [items[idx + 1], items[idx]] = [items[idx], items[idx + 1]]; renderTargets(); };
        badge.appendChild(dn);
      }
      const del = document.createElement('button');
      del.type = 'button';
      del.textContent = '×';
      del.onclick = () => { items.splice(idx, 1); renderTargets(); };
      badge.appendChild(del);

      pList.appendChild(badge);
    });

    row.appendChild(pList);
    tList.appendChild(row);
  }
}

async function analyzeAndPrepare() {
  const baseSource = document.getElementById('baseSourceSelect').value;
  if (!baseSource) { alert("Choisissez d'abord un fichier pivot."); return; }

  const res = await fetch('?action=analyze', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({
      base_source: baseSource,
      link_groups: state.linkGroups,
      mappings: state.mappings,
      include_unmatched: document.getElementById('includeUnmatched').checked,
    }),
  });
  const data = await res.json();
  if (!data.ok) { alert(data.error); return; }
  state.lastAnalysis = data;
  renderReport(data);
}

function renderReport(data) {
  const sec = document.getElementById('reportSection');
  sec.style.display = 'block';

  const mBox = document.getElementById('missingBox');
  if (!data.missing || !data.missing.length) {
    mBox.innerHTML = `<div style="color:#065f46;font-weight:600;">Aucun élément introuvable dans les fichiers liés (${data.total_base} lignes analysées).</div>`;
  } else {
    const lines = data.missing.map(m => `<li>Ligne ${m.base_line} — <strong>${m.label}</strong> : absent de <em>${m.missing_sources.join(', ')}</em></li>`).join('');
    mBox.innerHTML = `<div class="missing-list"><strong>${data.missing.length} élément(s) non retrouvé(s) :</strong><ul>${lines}</ul></div>`;
  }

  const aBox = document.getElementById('ambiguitiesBox');
  aBox.innerHTML = '';
  if (data.ambiguities && data.ambiguities.length) {
    aBox.innerHTML = `<h3>Correspondances multiples (${data.ambiguities.length}) — Choisissez l'entrée à garder :</h3>`;
    for (const amb of data.ambiguities) {
      const card = document.createElement('div');
      card.className = 'ambig-card';
      card.innerHTML = `<div><strong>Source : ${amb.sec_source}</strong> | Ligne pivot #${amb.base_line}</div>`;

      amb.candidates.forEach((cand, cIdx) => {
        const summary = Object.entries(cand).filter(([, v]) => v).map(([k, v]) => `${k}: ${v}`).join(' | ');
        const lbl = document.createElement('label');
        lbl.className = 'cand-opt';
        lbl.innerHTML = `<input type="radio" name="${amb.id}" value="${cIdx}" ${cIdx === 0 ? 'checked' : ''}> ${summary}`;
        card.appendChild(lbl);
      });

      const ignoreLbl = document.createElement('label');
      ignoreLbl.className = 'cand-opt';
      ignoreLbl.innerHTML = `<input type="radio" name="${amb.id}" value="-1"> <em>Ignorer la correspondance dans ${amb.sec_source}</em>`;
      card.appendChild(ignoreLbl);

      aBox.appendChild(card);
    }
  }
}

async function generateFinalXml() {
  const choices = {};
  if (state.lastAnalysis && state.lastAnalysis.ambiguities) {
    for (const amb of state.lastAnalysis.ambiguities) {
      const checked = document.querySelector(`input[name="${amb.id}"]:checked`);
      choices[amb.id] = checked ? parseInt(checked.value, 10) : 0;
    }
  }

  const res = await fetch('?action=export_xml', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({
      ambiguity_choices: choices,
      drop_missing_rows: document.getElementById('dropMissingRows').checked,
      mappings: state.mappings,
    }),
  });
  const data = await res.json();
  if (!data.ok) { alert(data.error); return; }

  const outBox = document.getElementById('xmlOutputBox');
  outBox.style.display = 'block';
  document.getElementById('xmlPreview').value = data.xml;

  const blob = new Blob([data.xml], { type: 'application/xml;charset=utf-8' });
  const url = URL.createObjectURL(blob);
  document.getElementById('downloadXmlLink').href = url;
  alert(`Export généré avec succès (${data.exported_count} inscriptions).`);
}

async function resetAll() {
  await fetch('?action=reset', { method: 'POST' });
  state.sources = {};
  state.selectedSource = null;
  state.linkGroups = [];
  state.targetDefs = [...DEFAULT_TARGET_FIELDS];
  state.mappings = Object.fromEntries(DEFAULT_TARGET_FIELDS.map(t => [t.key, []]));
  state.lastAnalysis = null;
  document.getElementById('reportSection').style.display = 'none';
  syncBaseSelect();
  renderAll();
}

syncIofCatalogSelect();
syncBaseSelect();
renderAll();
</script>
</body>
</html>

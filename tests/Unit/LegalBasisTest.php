<?php

/** Every legal-basis ID referenced from code, config or lang/en is an entry of docs/legal-basis.md. */

const PW_LB_ID = '/\bLB-[A-Z0-9]+(?:-[A-Z0-9]+)+\b/';

/** @return array<string, list<string>> ID => files referencing it */
function pwLegalBasisReferences(): array
{
    $refs = [];

    foreach (['src', 'config', 'lang/en'] as $dir) {
        $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(pwPath($dir), FilesystemIterator::SKIP_DOTS));

        foreach ($items as $item) {
            if (!$item->isFile() || !str_ends_with($item->getFilename(), '.php')) {
                continue;
            }

            preg_match_all(PW_LB_ID, (string) file_get_contents($item->getPathname()), $m);

            foreach (array_unique($m[0]) as $id) {
                $refs[$id][] = strtr(substr($item->getPathname(), strlen(pwPath()) + 1), DIRECTORY_SEPARATOR, '/');
            }
        }
    }

    return $refs;
}

/** @return array<string, string> ID => entry text, from the `## LB-...` headings */
function pwLegalBasisEntries(): array
{
    $doc = str_replace("\r\n", "\n", (string) file_get_contents(pwPath('docs/legal-basis.md')));
    preg_match_all('/^## (LB-[A-Z0-9]+(?:-[A-Z0-9]+)+)\b[^\n]*\n(.*?)(?=^## |\z)/ms', $doc, $m, PREG_SET_ORDER);

    $entries = [];
    foreach ($m as [, $id, $body]) {
        $entries[$id] = $body;
    }

    return $entries;
}

it('documents every legal-basis ID the package references', function () {
    $refs = pwLegalBasisReferences();
    $entries = pwLegalBasisEntries();

    expect($refs)->not->toBeEmpty()
        ->and(array_keys($refs))->toContain('LB-EU-WITHDRAWAL-14', 'LB-SK-DIGITAL-WAIVER');

    $missing = array_diff_key($refs, $entries);
    expect($missing)->toBe([], 'IDs without an entry in docs/legal-basis.md: ' . json_encode($missing));
});

it('gives every entry the fields an audit needs', function () {
    $entries = pwLegalBasisEntries();

    expect($entries)->not->toBeEmpty();
    foreach ($entries as $id => $body) {
        foreach (['Jurisdiction', 'Act', 'Provision', 'Version relied on', 'Checked', 'Sources', 'Used in'] as $field) {
            expect(str_contains($body, '**' . $field . ':**'))->toBeTrue($id . ' lacks ' . $field);
        }
    }
});

it('names the default withdrawal period of its entry', function () {
    expect(Elcreator\aPaywall\Withdrawal\WithdrawalSettings::DEFAULT_PERIOD_DAYS)->toBe(14)
        ->and(Elcreator\aPaywall\Withdrawal\WithdrawalSettings::fromConfig([])->periodDays)->toBe(14)
        ->and((require pwPath('config/aPaywall.php'))['withdrawal']['period_days'])->toBe(14);
});

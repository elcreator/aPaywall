<?php

/**
 * The session refresh relies on the core firing OnWebPageInit before it checks access to the
 * document: in getDocumentObjectFromCache() for a cached page and in getDocumentObject() for the
 * database load, both reached through prepareResponse(). These tests read the core the suite runs
 * against and fail if a core update changes that order.
 */

function pwCoreMethod(string $name): string
{
    $source = (string) file_get_contents(APAYWALL_EVO_CORE . '/src/Core.php');
    $start = strpos($source, 'public function ' . $name . '(');
    expect($start)->not->toBeFalse($name . ' not found in Core.php');
    $next = strpos($source, "\n    public function ", $start + 10);

    return substr($source, $start, $next === false ? null : $next - $start);
}

it('fires OnWebPageInit before prepareResponse() on both request paths', function () {
    $parser = pwCoreMethod('executeParser');
    $paths = preg_split('/->prepareResponse\(\);/', $parser);

    // Two calls: the id path and the alias path, each preceded by OnWebPageInit.
    expect($paths)->toHaveCount(3);
    foreach (array_slice($paths, 0, 2) as $before) {
        $init = max((int) strrpos($before, 'invokeEvent("OnWebPageInit")'), (int) strrpos($before, "invokeEvent('OnWebPageInit')"));
        expect($init)->toBeGreaterThan(0);
    }
});

it('checks access to cached and uncached documents only inside prepareResponse()', function () {
    $prepare = pwCoreMethod('prepareResponse');

    expect($prepare)->toContain('$this->getDocumentObjectFromCache($this->documentIdentifier, true)')
        ->toContain('$this->getDocumentObject(')
        ->and(pwCoreMethod('getDocumentObjectFromCache'))->toContain('$this->getUserDocGroups()')
        ->and(pwCoreMethod('getDocumentObject'))->toContain('->withoutProtected()');
});

it('reads the session groups that the refresh writes', function () {
    expect(pwCoreMethod('getUserDocGroups'))->toContain("\$_SESSION[\$context . 'Docgroups']")
        ->toContain("\$_SESSION['webDocgroups']");
});

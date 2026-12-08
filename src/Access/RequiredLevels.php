<?php

namespace Elcreator\aPaywall\Access;

use Elcreator\aPaywall\Levels\Level;
use Elcreator\aPaywall\Levels\Levels;
use Illuminate\Database\ConnectionInterface;

/**
 * Which level a document needs. Two sources, the higher wins:
 *
 * - the access level TV (a public document with a teaser): its value, or the TV default when the
 *   document's template has the TV; an unknown value fails closed (the highest level);
 * - for a private document (`privateweb`), the lowest level whose user group may read one of its
 *   document groups; the highest level when no level's group may.
 *
 * A document with neither is open to the lowest level.
 */
final class RequiredLevels
{
    /** @var array<int, string> */
    private array $memo = [];

    /** @var array<int, true> private documents that no level's group may read */
    private array $unopened = [];

    /** @var array<int, list<int>> document groups of the private documents loaded so far */
    private array $documentGroups = [];

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly Levels $levels,
        private readonly string $tvName,
    ) {
    }

    public function forDocument(int $id): Level
    {
        return $this->levels->resolve($this->forDocuments([$id])[$id] ?? null);
    }

    /**
     * @param list<int> $ids
     * @return array<int, string> level code by document id, for the ids that exist
     */
    public function forDocuments(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $id) => $id > 0)));
        $missing = array_values(array_filter($ids, fn (int $id) => !isset($this->memo[$id])));

        if ($missing !== []) {
            foreach ($this->load($missing) as $id => $code) {
                $this->memo[$id] = $code;
            }
        }

        $out = [];
        foreach ($ids as $id) {
            if (isset($this->memo[$id])) {
                $out[$id] = $this->memo[$id];
            }
        }

        return $out;
    }

    /** False for a private document that no configured level opens: no level can be offered for it. */
    public function openedByLevel(int $id): bool
    {
        $this->forDocuments([$id]);

        return !isset($this->unopened[$id]);
    }

    /**
     * The document groups of a private document, which the core checks a reader's groups against;
     * null for a public document (and one that does not exist).
     *
     * @return list<int>|null
     */
    public function documentGroups(int $id): ?array
    {
        $this->forDocuments([$id]);

        return $this->documentGroups[$id] ?? null;
    }

    /**
     * The level the TV of a loaded document object asks for. The core keeps a TV in the document
     * object as `[name, value, display, display_params, type]`; a plain value is accepted too.
     *
     * @param array<string, mixed> $document
     */
    public function forDocumentObject(array $document): Level
    {
        $tv = $document[$this->tvName] ?? null;
        $value = is_array($tv) ? ($tv[1] ?? null) : $tv;

        return $this->levels->resolve(is_scalar($value) ? (string) $value : null);
    }

    /**
     * @param list<int> $ids
     * @return array<int, string>
     */
    private function load(array $ids): array
    {
        $tv = $this->db->table('site_tmplvars')->where('name', $this->tvName)->first(['id', 'default_text']);
        $tvId = $tv === null ? 0 : (int) $tv->id;

        $rows = $this->db->table('site_content as sc')
            ->leftJoin('site_tmplvar_templates as stt', function ($join) use ($tvId) {
                $join->on('stt.templateid', '=', 'sc.template')->where('stt.tmplvarid', '=', $tvId);
            })
            ->leftJoin('site_tmplvar_contentvalues as tvc', function ($join) use ($tvId) {
                $join->on('tvc.contentid', '=', 'sc.id')->where('tvc.tmplvarid', '=', $tvId);
            })
            ->whereIn('sc.id', $ids)
            ->get(['sc.id', 'sc.privateweb', 'stt.tmplvarid as assigned', 'tvc.value']);

        $private = [];
        $out = [];

        foreach ($rows as $row) {
            $id = (int) $row->id;
            // Only a TV of the document's current template counts, as in the core's document object:
            // a value left behind by a former template is ignored.
            $value = '';

            if ($row->assigned !== null) {
                $value = (string) ($row->value ?? '');
                $value = $value !== '' ? $value : (string) ($tv->default_text ?? '');
            }

            $out[$id] = $this->levels->resolve($value);

            if ((int) $row->privateweb === 1) {
                $private[] = $id;
            }
        }

        if ($private !== []) {
            foreach ($private as $id) {
                $this->documentGroups[$id] = [];
            }
            $this->db->table('document_groups')->whereIn('document', $private)->get(['document', 'document_group'])
                ->each(function ($row) {
                    $this->documentGroups[(int) $row->document][] = (int) $row->document_group;
                });

            $groups = [];
            $this->db->table('document_groups as dg')
                ->join('membergroup_access as mga', 'mga.documentgroup', '=', 'dg.document_group')
                ->join('membergroup_names as mgn', 'mgn.id', '=', 'mga.membergroup')
                ->whereIn('dg.document', $private)
                ->get(['dg.document', 'mgn.name'])
                ->each(function ($row) use (&$groups) {
                    $groups[(int) $row->document][] = (string) $row->name;
                });

            foreach ($private as $id) {
                $byGroup = $this->levels->lowestGrantedBy($groups[$id] ?? []);

                if ($byGroup === null) {
                    $this->unopened[$id] = true;
                }

                $out[$id] = $this->levels->max($out[$id], $byGroup ?? $this->levels->highest());
            }
        }

        return array_map(static fn (Level $level): string => $level->code, $out);
    }
}

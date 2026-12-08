<?php

namespace Elcreator\aPaywall\Support;

use Elcreator\aPaywall\Levels\Levels;
use Illuminate\Database\ConnectionInterface;

/**
 * Creates the access level TV, or updates its options, from the configured levels: a dropdown of
 * the level labels storing level codes, the lowest level by default. Templates are only added,
 * never removed. Values already stored are left as they are; a value that is no longer a level
 * locks its document for all but the highest level (Levels::resolve()).
 */
final class TvSync
{
    public function __construct(private readonly ConnectionInterface $db)
    {
    }

    /** @param list<int> $templateIds templates to give the TV */
    public function sync(Levels $levels, string $name, string $caption, string $description, array $templateIds = []): int
    {
        $values = [
            'type' => 'dropdown',
            'caption' => mb_substr($caption, 0, 80),
            'description' => mb_substr($description, 0, 255),
            'elements' => $levels->tvElements(),
            'default_text' => $levels->lowest()->code,
            'editedon' => time(),
        ];

        $id = (int) $this->db->table('site_tmplvars')->where('name', $name)->value('id');

        if ($id > 0) {
            $this->db->table('site_tmplvars')->where('id', $id)->update($values);
        } else {
            $id = (int) $this->db->table('site_tmplvars')->insertGetId($values + ['name' => $name, 'createdon' => time()]);
        }

        foreach (array_unique(array_filter(array_map('intval', $templateIds), static fn (int $t) => $t > 0)) as $templateId) {
            $this->db->table('site_tmplvar_templates')->insertOrIgnore(['tmplvarid' => $id, 'templateid' => $templateId, 'rank' => 0]);
        }

        return $id;
    }
}

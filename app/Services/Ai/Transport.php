<?php
declare(strict_types=1);

namespace App\Services\Ai;

/**
 * Σύνδεση με το μοντέλο. Επιστρέφει κανονικοποιημένη απάντηση:
 * content = [['type' => 'text', 'text' => …] | ['type' => 'tool_use', 'id' => …, 'name' => …, 'input' => […]]],
 * raw = το περιεχόμενο όπως ήρθε (επιστρέφεται αυτούσιο στον επόμενο γύρο εργαλείων),
 * stop = stop reason, usage = ['in', 'out', 'cache_read', 'cache_write'], model = μοντέλο που απάντησε.
 */
interface Transport
{
    public function send(array $req): array;
}

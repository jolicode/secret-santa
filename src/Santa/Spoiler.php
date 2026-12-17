<?php

/*
 * This file is part of the Secret Santa project.
 *
 * (c) JoliCode <coucou@jolicode.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace JoliCode\SecretSanta\Santa;

use JoliCode\SecretSanta\Model\SecretSanta;

class Spoiler
{
    private const int MAX_DECODED_BYTES = 1_000_000;

    public function encode(SecretSanta $santa): string
    {
        $givers = [];

        $associations = $santa->getAssociations();

        // Sort givers array to have a consistent order and reduce spoiler size by using a chain
        // user1 offers to user2 who offers to user3 who offers to ... who offers to user1
        $current = array_key_first($associations);

        while (true) {
            $giverUser = $santa->getUser($current);
            $givers[$current] = $giverUser->getName() ?: $giverUser->getIdentifier();

            $next = $associations[$current];

            // Stop when we loop back to the beginning
            if (\array_key_exists($next, $givers)) {
                break;
            }

            $current = $next;
        }

        return 'v3@' . base64_encode(gzencode(json_encode(array_values($givers))));
    }

    /**
     * @return array<string, string>|null
     */
    public function decode(string $string): ?array
    {
        $string = trim($string);

        $version = substr($string, 0, strpos($string, '@'));
        $encoded = substr($string, \strlen($version) + 1);

        return match ($version) {
            'v1' => $this->decodeV1($encoded),
            'v2' => $this->decodeV2($encoded),
            'v3' => $this->decodeV3($encoded),
            default => null,
        };
    }

    /**
     * @return array<string, string>|null
     */
    private function decodeV1(string $encoded): ?array
    {
        $v2Decoded = $this->decodeV2($encoded);

        if (!$v2Decoded) {
            return null;
        }

        $associations = [];

        foreach ($v2Decoded as $giver => $receiver) {
            $associations['@' . $giver] = '@' . $receiver;
        }

        return $associations;
    }

    /**
     * @return array<string, string>|null
     */
    private function decodeV2(string $encoded): ?array
    {
        $base64Decoded = base64_decode($encoded, true);

        if (!$base64Decoded) {
            return null;
        }

        return $this->decodeNames($base64Decoded);
    }

    /**
     * @return array<string, string>|null
     */
    private function decodeV3(string $encoded): ?array
    {
        $base64Decoded = base64_decode($encoded, true);

        if (!$base64Decoded) {
            return null;
        }

        // Bound the inflated size: a spoil code only holds a list of names, and an unbounded
        // gzdecode() on this public endpoint would let a tiny payload act as a decompression bomb.
        // Over the cap, gzdecode() stops inflating and warns instead of returning the data, which
        // we silence here and treat as an invalid (too large) code.
        $gzDecoded = @gzdecode($base64Decoded, self::MAX_DECODED_BYTES);

        if (!$gzDecoded) {
            return null;
        }

        $names = $this->decodeNames($gzDecoded);

        if (null === $names || !array_is_list($names)) {
            return null;
        }

        $count = \count($names);
        $associations = [];

        for ($i = 0; $i < $count - 1; ++$i) {
            $associations[$names[$i]] = $names[$i + 1];
        }
        $associations[$names[$count - 1]] = $names[0];

        return $associations;
    }

    /**
     * The code is pasted on a public page, so its JSON can be anything: only accept names.
     *
     * @return non-empty-array<string>|null
     */
    private function decodeNames(string $json): ?array
    {
        $names = json_decode($json, true);

        if (!\is_array($names) || [] === $names || !array_all($names, static fn (mixed $name) => \is_string($name))) {
            return null;
        }

        return $names;
    }
}

<?php

namespace BookStack\Search;

/**
 * A custom text tokenizer which records & provides insight needed for our search indexing.
 * We used to use basic strtok() but this class does the following which that lacked:
 * - Tracks and provides the current/previous delimiter that we've stopped at.
 * - Returns empty tokens upon parsing a delimiter.
 */
class SearchTextTokenizer
{
    protected int $currentIndex = 0;
    protected int $length;
    protected string $currentDelimiter = '';
    protected string $previousDelimiter = '';

    public function __construct(
        protected string $text,
        protected string $delimiters = ' '
    ) {
        $this->length = strlen($this->text);
    }

    /**
     * Get the current delimiter to be found.
     */
    public function currentDelimiter(): string
    {
        return $this->currentDelimiter;
    }

    /**
     * Get the previous delimiter found.
     */
    public function previousDelimiter(): string
    {
        return $this->previousDelimiter;
    }

    /**
     * Get the next token between delimiters.
     * Returns false if there's no further tokens.
     */
    public function next(): string|false
    {
        $token = '';
        $i = $this->currentIndex;

        while ($i < $this->length) {
            $char = $this->characterAt($i);
            $charLength = strlen($char);

            if (str_contains($this->delimiters, $char)) {
                $this->previousDelimiter = $this->currentDelimiter;
                $this->currentDelimiter = $char;
                $this->currentIndex = $i + $charLength;
                return $token;
            }

            $token .= $char;
            $i += $charLength;
        }

        if ($token) {
            $this->currentIndex = $this->length;
            $this->previousDelimiter = $this->currentDelimiter;
            $this->currentDelimiter = '';
            return $token;
        }

        return false;
    }

    /**
     * Read the whole UTF-8 character starting at the given byte offset.
     *
     * Stepping a byte at a time would split multi-byte characters apart, and since
     * our delimiters include multi-byte characters ("«" and "»") a byte of an
     * unrelated character could otherwise be mistaken for a delimiter, leaving
     * behind fragments which aren't valid UTF-8.
     */
    protected function characterAt(int $index): string
    {
        $leadByte = ord($this->text[$index]);

        $length = match (true) {
            $leadByte >= 0xF0 => 4,
            $leadByte >= 0xE0 => 3,
            $leadByte >= 0xC0 => 2,
            default => 1,
        };

        return substr($this->text, $index, $length);
    }
}

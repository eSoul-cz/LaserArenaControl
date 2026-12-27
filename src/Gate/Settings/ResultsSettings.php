<?php

declare(strict_types=1);

namespace App\Gate\Settings;

use App\Core\App;
use Lsr\Core\Config;
use Lsr\Core\Constants;

readonly class ResultsSettings extends GateSettings
{
    use WithTime;

    public const int DEFAULT_MESSAGE_AFTER = 30;
    public const int MAX_MESSAGE_AFTER = 600;

    /**
     * @param int $messageAfter Seconds before the message of {@see HiddenResultsStyle::REVEAL} comes
     */
    public function __construct(
        ?int                      $time = null,
        public HiddenResultsStyle $hiddenStyle = HiddenResultsStyle::REVEAL,
        public int                $messageAfter = self::DEFAULT_MESSAGE_AFTER,
    ) {
        /** @var Config $config */
        $config = App::getService('config');
        // Get default value from config or deprecated constant
        $this->time = (int) ($time ?? $config->getConfig('ENV')['GAME_RESULTS_TIME'] ?? Constants::GAME_RESULTS_TIME);
    }

    /** @param array<string,mixed> $data The fields of the settings form */
    public static function fromForm(array $data): self {
        $time = isset($data['time']) && is_numeric($data['time']) ? (int) $data['time'] : null;
        $style = is_string($data['hidden-style'] ?? null) ? HiddenResultsStyle::tryFrom($data['hidden-style']) : null;
        $after = isset($data['message-after']) && is_numeric($data['message-after'])
            ? max(0, min(self::MAX_MESSAGE_AFTER, (int) $data['message-after']))
            : self::DEFAULT_MESSAGE_AFTER;
        return new self($time, $style ?? HiddenResultsStyle::REVEAL, $after);
    }

    /**
     * A field at its default is left out: settings nobody changed stay readable by the version before the hidden
     * screens, which refuses fields it does not know.
     *
     * @return array<string,mixed>
     */
    public function __serialize(): array {
        $data = ['time' => $this->time];
        if ($this->hiddenStyle !== HiddenResultsStyle::REVEAL) {
            $data['hiddenStyle'] = $this->hiddenStyle;
        }
        if ($this->messageAfter !== self::DEFAULT_MESSAGE_AFTER) {
            $data['messageAfter'] = $this->messageAfter;
        }
        return $data;
    }

    /**
     * Settings saved before the hidden screens could be chosen lack them.
     *
     * @param array<string,mixed> $data
     */
    public function __unserialize(array $data): void {
        $time = $data['time'] ?? null;
        $style = $data['hiddenStyle'] ?? null;
        $after = $data['messageAfter'] ?? null;
        $this->time = is_int($time) ? $time : null;
        $this->hiddenStyle = $style instanceof HiddenResultsStyle ? $style : HiddenResultsStyle::REVEAL;
        $this->messageAfter = is_int($after) ? $after : self::DEFAULT_MESSAGE_AFTER;
    }
}

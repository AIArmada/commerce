<?php

declare(strict_types=1);

namespace Faker;

use DateTimeImmutable;
use DateTimeInterface;

/**
 * @property string $company
 * @property string $uuid
 * @property string $slug
 * @property string $sentence
 * @method string address()
 * @method bool boolean(int $chanceOfGettingTrue = 50)
 * @method string bothify(string $string = '??##')
 * @method string city()
 * @method string company()
 * @method string companyEmail()
 * @method string country()
 * @method string countryCode()
 * @method DateTimeImmutable dateTimeBetween(DateTimeInterface|string $startDate = '-30 years', DateTimeInterface|string $endDate = 'now', ?string $timezone = null)
 * @method string ean13()
 * @method string email()
 * @method string firstName()
 * @method string imageUrl(int $width = 640, int $height = 480, ?string $category = null, bool $randomize = true, ?string $word = null, bool $gray = false, string $format = 'png')
 * @method string jobTitle()
 * @method string ipv4()
 * @method string lastName()
 * @method float latitude()
 * @method string lexify(string $string = '????')
 * @method float longitude()
 * @method string name()
 * @method int numberBetween(int $min = 0, int $max = 2147483647)
 * @method string numerify(string $string = '###')
 * @method self optional(float $weight = 0.5, mixed $default = null)
 * @method string paragraph(int $nbSentences = 3, bool $variableNbSentences = true)
 * @method ($asText is true ? string : list<string>) paragraphs(int $nb = 3, bool $asText = false)
 * @method string phoneNumber()
 * @method mixed passthrough(mixed $value)
 * @method string postcode()
 * @method mixed randomElement(array $array = [])
 * @method float randomFloat(int $nbMaxDecimals = 0, int|float $min = 0, int|float $max = 2147483647)
 * @method int randomNumber(?int $nbDigits = null, bool $strict = false)
 * @method string regexify(string $regex = '')
 * @method string safeColorName()
 * @method string safeEmail()
 * @method string secondaryAddress()
 * @method string sentence(int $nbWords = 6, bool $variableNbWords = true)
 * @method string state()
 * @method string stateAbbr()
 * @method string streetAddress()
 * @method self unique(bool $reset = false, int $maxRetries = 10000)
 * @method string url()
 * @method string userAgent()
 * @method string uuid()
 * @method string text(int $maxNbChars = 200)
 * @method string languageCode()
 * @method string randomLetter()
 * @method string word()
 * @method ($asText is true ? string : list<string>) words(int $nb = 3, bool $asText = false)
 */
class Generator
{
    public string $company;

    public string $uuid;

    public string $slug;

    public string $sentence;

    public function address(): string {}

    public function boolean(int $chanceOfGettingTrue = 50): bool {}

    public function bothify(string $string = '??##'): string {}

    public function city(): string {}

    public function company(): string {}

    public function companyEmail(): string {}

    public function country(): string {}

    public function countryCode(): string {}

    public function dateTimeBetween(DateTimeInterface | string $startDate = '-30 years', DateTimeInterface | string $endDate = 'now', ?string $timezone = null): DateTimeImmutable {}

    public function ean13(): string {}

    public function email(): string {}

    public function firstName(): string {}

    public function imageUrl(int $width = 640, int $height = 480, ?string $category = null, bool $randomize = true, ?string $word = null, bool $gray = false, string $format = 'png'): string {}

    public function jobTitle(): string {}

    public function ipv4(): string {}

    public function lastName(): string {}

    public function latitude(): float {}

    public function lexify(string $string = '????'): string {}

    public function longitude(): float {}

    public function name(): string {}

    public function numberBetween(int $min = 0, int $max = 2147483647): int {}

    public function numerify(string $string = '###'): string {}

    public function optional(float $weight = 0.5, mixed $default = null): self {}

    public function paragraph(int $nbSentences = 3, bool $variableNbSentences = true): string {}

    /**
     * @return ($asText is true ? string : list<string>)
     */
    public function paragraphs(int $nb = 3, bool $asText = false): array | string {}

    public function phoneNumber(): string {}

    public function passthrough(mixed $value): mixed {}

    public function postcode(): string {}

    /**
     * @param  array<int|string, mixed>  $array
     */
    public function randomElement(array $array = []): mixed {}

    public function randomFloat(int $nbMaxDecimals = 0, int | float $min = 0, int | float $max = 2147483647): float {}

    public function randomNumber(?int $nbDigits = null, bool $strict = false): int {}

    public function regexify(string $regex = ''): string {}

    public function safeColorName(): string {}

    public function safeEmail(): string {}

    public function secondaryAddress(): string {}

    public function sentence(int $nbWords = 6, bool $variableNbWords = true): string {}

    public function state(): string {}

    public function stateAbbr(): string {}

    public function streetAddress(): string {}

    public function unique(bool $reset = false, int $maxRetries = 10000): self {}

    public function url(): string {}

    public function userAgent(): string {}

    public function uuid(): string {}

    public function text(int $maxNbChars = 200): string {}

    public function languageCode(): string {}

    public function randomLetter(): string {}

    public function word(): string {}

    /**
     * @return ($asText is true ? string : list<string>)
     */
    public function words(int $nb = 3, bool $asText = false): array | string {}
}

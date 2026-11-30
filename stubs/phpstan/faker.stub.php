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
 *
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
 * @method mixed randomElement(array<array-key, mixed> $array = [])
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
class Generator {}

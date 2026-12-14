<?php

/** Country-scoped postcode centroids from administrator-supplied reference data. */
class PostcodeCoordinates
{
    const KM_PER_MILE = 1.609344;
    const MAX_MILES = 500;

    public static function defaultCountry()
    {
        return defined('POSTCODE_SEARCH_COUNTRY') ? self::country(POSTCODE_SEARCH_COUNTRY) : '';
    }

    public static function country($value)
    {
        return is_string($value) && preg_match('/^[A-Za-z]{2}$/D', $value) ? strtoupper($value) : '';
    }

    public static function normalize($postcode, $country)
    {
        if (!is_string($postcode))
        {
            return '';
        }
        $key = strtoupper(str_replace(array(' ', '-'), '', trim($postcode)));
        if (!preg_match('/^[A-Z0-9]{1,16}$/D', $key))
        {
            return '';
        }
        if ($country === 'GB' && !preg_match('/^(?:GIR0AA|[A-Z]{1,2}[0-9][A-Z0-9]?[0-9][ABD-HJLNP-UW-Z]{2})$/D', $key))
        {
            return '';
        }
        return $key;
    }

    public static function displayPostcode($key, $country)
    {
        return $country === 'GB' && $key !== '' ? substr($key, 0, -3) . ' ' . substr($key, -3) : $key;
    }

    public static function radiusMiles($radius, $unit)
    {
        if (!is_string($radius) || !preg_match('/^[0-9]{1,4}(?:\.[0-9]{1,3})?$/D', $radius))
        {
            throw new InvalidArgumentException('Enter a positive numeric radius.');
        }
        $miles = (float) $radius / ($unit === 'km' ? self::KM_PER_MILE : 1);
        if ($miles <= 0 || $miles > self::MAX_MILES)
        {
            throw new InvalidArgumentException('Enter a radius up to 500 miles or 804.672 kilometres.');
        }
        return $miles;
    }

    public static function resolve($db, $postcode, $country)
    {
        $country = self::country($country);
        $key = self::normalize($postcode, $country);
        if ($country === '' || $key === '')
        {
            throw new InvalidArgumentException('Enter a valid postcode and two-letter country code.');
        }
        $sql = 'SELECT latitude, longitude FROM postcode_coordinates WHERE country_code='
            . $db->makeQueryString($country) . ' AND postcode=' . $db->makeQueryString($key)
            . ' AND ' . self::coordinateCheck('latitude', 'longitude');
        try
        {
            if ($db->query($sql, true) !== false && ($row = $db->getAssoc()))
            {
                $row['country'] = $country;
                return $row;
            }
        }
        catch (mysqli_sql_exception $error)
        {
            throw new RuntimeException('Could not read postcode reference data.', 0, $error);
        }
        throw new RuntimeException('No local coordinates are available for this postcode.');
    }

    public static function joinSQL($db, $candidateTable, $country)
    {
        $defaultCountry = $db->makeQueryString(self::defaultCountry());
        return ' LEFT JOIN postcode_coordinates pc ON pc.country_code=' . $db->makeQueryString($country)
            . ' AND pc.country_code=CONVERT(COALESCE(NULLIF(UPPER(TRIM(' . $candidateTable . '.country)),\'\'),' . $defaultCountry
            . ') USING ascii) COLLATE ascii_bin'
            . ' AND pc.postcode=CONVERT(UPPER(REPLACE(REPLACE(TRIM(' . $candidateTable . '.zip),\' \',\'\'),\'-\',\'\')) USING ascii) COLLATE ascii_bin'
            . ' AND ' . self::coordinateCheck('pc.latitude', 'pc.longitude');
    }

    public static function distanceSQL($origin)
    {
        $latitude = sprintf('%.7F', (float) $origin['latitude']);
        $longitude = sprintf('%.7F', (float) $origin['longitude']);
        // Haversine great-circle distance. Explicit NULL avoids LEAST/GREATEST ambiguity.
        return 'CASE WHEN pc.postcode IS NOT NULL THEN 7917.5226 * ASIN(SQRT(LEAST(1,'
            . ' POW(SIN(RADIANS(pc.latitude - (' . $latitude . ')) / 2), 2)'
            . ' + COS(RADIANS(' . $latitude . ')) * COS(RADIANS(pc.latitude))'
            . ' * POW(SIN(RADIANS(pc.longitude - (' . $longitude . ')) / 2), 2)))) END';
    }

    private static function coordinateCheck($latitude, $longitude)
    {
        return $latitude . ' BETWEEN -90 AND 90 AND ' . $longitude . ' BETWEEN -180 AND 180';
    }
}

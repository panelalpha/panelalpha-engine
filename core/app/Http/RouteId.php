<?php

namespace App\Http;

/**
 * The pattern of a route's numeric id. `whereNumber` takes any run of digits, and an action that types the id as int
 * then answered 99999999999999999999 with a 500 TypeError. Eighteen digits always fit an int, and no row has an id
 * that long, so a longer one is an ordinary 404.
 */
final class RouteId
{
    public const string PATTERN = '[0-9]{1,18}';
}

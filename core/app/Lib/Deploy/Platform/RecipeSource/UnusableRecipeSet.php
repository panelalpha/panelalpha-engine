<?php

namespace App\Lib\Deploy\Platform\RecipeSource;

/** A download that is no recipe set at all (empty, another layout, or a link out of the tree); the set in use stays. */
final class UnusableRecipeSet extends \RuntimeException {}

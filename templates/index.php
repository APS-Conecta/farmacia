<?php
declare(strict_types=1);
/** The SPA host: everything renders inside this one mount point, which holds aps-common's startup screen until the
 * app replaces it.
 */
?>
<div id="farmacia"><?php print_unescaped(\APS\Common\StartupScreen::html('Farmacia')); ?></div>

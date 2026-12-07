<?php

/**
 * @defgroup plugins_generic_issueApiWrite Issue API Write Plugin
 */

/**
 * @file plugins/generic/issueApiWrite/index.php
 *
 * Copyright (c) 2026 VLIM
 * Author: David Prudencio
 * Distributed under the GNU GPL v3. See <https://www.gnu.org/licenses/>.
 *
 * @ingroup plugins_generic_issueApiWrite
 * @brief Wrapper for the Issue API Write plugin.
 */
require_once('IssueApiWritePlugin.inc.php');

return new IssueApiWritePlugin();

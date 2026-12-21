<?php

# *******************************************************************
# NEEDS + Global
# *******************************************************************
$APPD = AppData::getInstance();

# *******************************************************************
# PROGRAM
# *******************************************************************

$User->logout();

# permanent login discard (revoke the token on the server too)
if (isset($_COOKIE[\PozarniPoplach\User::LOGIN_TOKEN_COOKIE])) {
    $User->revokeLoginToken($_COOKIE[\PozarniPoplach\User::LOGIN_TOKEN_COOKIE]);
}
unset($_COOKIE[\PozarniPoplach\User::LOGIN_TOKEN_COOKIE]);
\PozarniPoplach\User::setLoginTokenCookie(null, (bool) $APPD->getData('IS_HTTPS'));

# session discard
unset($_SESSION['user']);
unset($_SESSION['user_id']);
if (session_status() === PHP_SESSION_ACTIVE) {
    session_regenerate_id(true);
}
//session_unset();
//session_destroy();

$APPD->MESSAGES['logout']['result'] = 'logout';
$APPD->hibernateMessages();

# redirect to home /
header('Location: ' . $APPD->getData('BASE_URL'));
header("Connection: close");
return;

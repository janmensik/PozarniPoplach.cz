<?php

use Janmensik\Jmlib\AppData;
use Janmensik\Jmlib\Database;

/** @var Database $DB */

# *******************************************************************
# NEEDS + Global
# *******************************************************************

if (!isset($User)) {
    $User = new \PozarniPoplach\User($DB, $CASBIN);
}

$APPD = AppData::getInstance();
$APPD->setData('PAGE', 'login');

# *******************************************************************
# PROGRAM
# *******************************************************************

# empty form
if (empty($_POST['email']) || empty($_POST['password'])) {
    $APPD->MESSAGES['error']['login'] = 'empty';
    $APPD->MESSAGES['form_keep']['email'] = $_POST['email'] ?? '';
    $APPD->MESSAGES['form_keep']['permanent'] = $_POST['permanent'] ?? false;

    $APPD->hibernateMessages();

    header('Location: ' . $APPD->getData('BASE_URL') . '/login');
    header("Connection: close");
    return;
} else {
    $user_id = null;
    $user_id = $User->verify($_POST['email'], $_POST['password']);

    # unverified
    if (!$user_id) {
        $APPD->MESSAGES['error']['login'] = 'wrong';
        $APPD->MESSAGES['form_keep']['email'] = $_POST['email'];
        $APPD->MESSAGES['form_keep']['permanent'] = $_POST['permanent'];
        $APPD->hibernateMessages();

        header('Location: ' . $APPD->getData('BASE_URL') . '/login');
        header("Connection: close");
        return;
    }

    # set permanent login (30 days, revocable token)
    if (!empty($_POST['permanent'])) {
        $login_token = $User->createLoginToken((int) $User->getUser('id'));
        if ($login_token) {
            \PozarniPoplach\User::setLoginTokenCookie($login_token, (bool) $APPD->getData('IS_HTTPS'));
        }
    }

    # verified
    session_regenerate_id(true); // Prevent session fixation
    \PozarniPoplach\Csrf::rotate();
    $APPD->setData('USER', $User->load($user_id));
    $_SESSION['user_id'] = $user_id;

    $APPD->MESSAGES['saved']['login'] = 'logged';
    $APPD->hibernateMessages();

    // Honour redirect-after-login (e.g. /activate/XXXX stored before login)
    $redirectAfterLogin = $_SESSION['login_redirect'] ?? null;
    unset($_SESSION['login_redirect']);
    if ($redirectAfterLogin && str_starts_with($redirectAfterLogin, '/')) {
        header('Location: ' . $APPD->getData('BASE_URL') . $redirectAfterLogin);
    } else {
        header('Location: ' . $APPD->getData('BASE_URL'));
    }
    header("Connection: close");
    return;
}

# *******************************************************************
# OUTPUT
# *******************************************************************

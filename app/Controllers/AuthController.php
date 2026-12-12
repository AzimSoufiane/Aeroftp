<?php
declare(strict_types=1);

namespace AeroFTP\Controllers;

use AeroFTP\Core\App;
use AeroFTP\Core\Auth;
use AeroFTP\Core\Session;
use AeroFTP\Core\Validator;
use AeroFTP\Models\ActivityLog;
use AeroFTP\Models\User;

final class AuthController extends Controller
{
    public function showLogin(): void
    {
        if (Auth::user()) {
            $this->redirect('/files');
            return;
        }
        $this->view('auth/login', ['title' => 'Connexion', 'old' => Session::old(),
            'canRegister' => (bool) App::config('security.allow_registration', true)]);
    }

    public function login(): void
    {
        $v = new Validator($_POST);
        $login = mb_substr($v->str('login'), 0, 255);
        $password = $v->raw('password');
        $generic = 'Identifiant ou mot de passe incorrect.';
        if ($login === '' || $password === '') {
            Session::old(['login' => $login]);
            $this->redirect('/login', 'error', $generic);
            return;
        }
        $user = User::findByLogin($login);
        if ($user !== null && User::isLocked($user)) {
            ActivityLog::log((int) $user['id'], 'login_failed', $login, ['reason' => 'locked']);
            Session::old(['login' => $login]);
            $this->redirect('/login', 'error', 'Trop de tentatives : compte temporairement verrouillé. Réessayez plus tard.');
            return;
        }
        // password_verify est appelé même sans compte pour ne pas révéler son existence par le temps de réponse.
        $hash = $user['password_hash'] ?? '$2y$10$usesomesillystringfore7hnbRJHxXVLeakoG8K30oukPsA.ztMG';
        if ($user === null || !password_verify($password, $hash) || !$user['is_active']) {
            if ($user !== null) {
                User::recordFailure((int) $user['id']);
            }
            ActivityLog::log($user ? (int) $user['id'] : null, 'login_failed', $login);
            Session::old(['login' => $login]);
            $this->redirect('/login', 'error', $user !== null && !$user['is_active'] ? 'Ce compte est désactivé.' : $generic);
            return;
        }
        User::recordSuccess((int) $user['id'], $password, $user['password_hash']);
        Session::login($user);
        ActivityLog::log((int) $user['id'], 'login');
        $this->redirect('/files');
    }

    public function showRegister(): void
    {
        if (!App::config('security.allow_registration', true)) {
            $this->redirect('/login', 'error', 'Les inscriptions sont fermées.');
            return;
        }
        $this->view('auth/register', ['title' => 'Inscription', 'old' => Session::old(), 'errors' => $_SESSION['_errors'] ?? []]);
        unset($_SESSION['_errors']);
    }

    public function register(): void
    {
        if (!App::config('security.allow_registration', true)) {
            $this->redirect('/login', 'error', 'Les inscriptions sont fermées.');
            return;
        }
        $v = new Validator($_POST);
        $v->required('username', 'Le nom d\'utilisateur')
            ->regex('username', '/^[A-Za-z0-9_.-]{3,50}$/', 'Nom d\'utilisateur : 3 à 50 caractères (lettres, chiffres, . _ -).')
            ->required('email', 'L\'e-mail')->email('email')->maxLength('email', 255, 'L\'e-mail')
            ->minLength('password', 10, 'Le mot de passe')
            ->maxLength('password', 4096, 'Le mot de passe');
        if ($v->raw('password') !== $v->raw('password_confirm')) {
            $v->error('password_confirm', 'Les mots de passe ne correspondent pas.');
        }
        if (!$v->fails()) {
            foreach (User::exists($v->str('username'), $v->str('email')) as $field) {
                $v->error($field, $field === 'username' ? 'Ce nom d\'utilisateur est déjà pris.' : 'Cet e-mail est déjà utilisé.');
            }
        }
        if ($v->fails()) {
            Session::old(['username' => $v->str('username'), 'email' => $v->str('email')]);
            $_SESSION['_errors'] = $v->errors();
            $this->redirect('/register');
            return;
        }
        $id = User::create($v->str('username'), $v->str('email'), $v->raw('password'));
        $user = User::find($id);
        ActivityLog::log($id, 'register', $user['username'], ['role' => $user['role']]);
        Session::login($user);
        ActivityLog::log($id, 'login');
        $this->redirect('/files', 'success', $user['role'] === 'admin'
            ? 'Bienvenue ! Premier compte créé : vous êtes administrateur.'
            : 'Bienvenue sur AeroFTP !');
    }

    public function logout(): void
    {
        $id = Session::userId();
        if ($id !== null) {
            ActivityLog::log($id, 'logout');
        }
        Session::logout();
        Auth::forget();
        Session::start();
        $this->redirect('/login', 'success', 'Vous êtes déconnecté.');
    }
}

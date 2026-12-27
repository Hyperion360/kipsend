<?php
namespace App\Controllers;
use App\Ops\LoginGuard;
use App\Support\Input;
use Kip\{App, Auth, Database, Mailer, Http\Request, Http\Response, Session, View};
use Kip\Routing\{Auth as AuthAttr, Post};

final class AuthController
{
    /** A password is the only factor here, and NIST SP 800-63B asks 15 characters of one. */
    public const MIN_PASSWORD = 15;
    /** The repeated-chunk check takes quadratic time and runs before a reset link is checked, so the input is bounded. */
    private const MAX_PASSWORD = 1024;

    /** Rows of keys and letters that people type straight through. */
    private const RUNS = ['abcdefghijklmnopqrstuvwxyz', '1234567890qwertyuiopasdfghjklzxcvbnm', '0123456789'];

    /**
     * Why a new password is refused, or null. Length does most of the work. This turns away what a
     * guesser tries first: one chunk repeated, a few characters, or a straight run, also when padded
     * with the account's own name, "password" or "kipsend". Every way of setting a password asks here.
     */
    public static function passwordProblem(string $password, string $email): ?string
    {
        if (strlen($password) < self::MIN_PASSWORD) {
            return 'Password must be at least ' . self::MIN_PASSWORD . ' characters.';
        }
        if (strlen($password) > self::MAX_PASSWORD) {
            return 'Password can be at most ' . self::MAX_PASSWORD . ' characters.';
        }
        $email = strtolower($email);
        $name = (string) strstr($email, '@', true);
        $known = array_filter([$email, strlen($name) >= 3 ? $name : '', 'password', 'kipsend']);
        $rest = str_replace($known, '', strtolower($password)); // what is left has to carry it
        $guessable = count(count_chars($rest, 1)) < 5
            || str_contains(substr($rest . $rest, 1, -1), $rest); // one chunk, repeated
        foreach (self::RUNS as $run) {
            $long = str_repeat($run, intdiv(strlen($rest), strlen($run)) + 2);
            $guessable = $guessable || str_contains($long, $rest) || str_contains(strrev($long), $rest);
        }
        return $guessable ? 'That password is too easy to guess. Use a few unrelated words.' : null;
    }

    /** The enum flags OauthController appends to /auth/login, and their messages. */
    private const OAUTH_ERRORS = [
        'failed' => 'That provider sign-in did not complete. Please try again.',
        'refused' => 'This provider cannot sign you in directly. Log in with your email and password first, then use its button again to link it to your account.',
    ];

    public function __construct(
        private Auth $auth,
        private View $view,
        private Session $session,
        private Request $request,
        private Mailer $mailer,
        private App $app,
        private OauthController $oauth,
        private LoginGuard $guard,
        private Database $db,
    ) {}

    public function login(): string
    {
        $flag = Input::str($this->request, 'oauth');
        return $this->loginView(isset(self::OAUTH_ERRORS[$flag]) ? self::OAUTH_ERRORS[$flag] : null);
    }

    #[Post]
    public function attempt(): Response|string
    {
        $email = $this->request->postStr('email');
        if ($this->guard->blocked($email, $this->request->ip)) {
            return new Response(
                $this->loginView('Too many attempts, try again in 15 minutes.'),
                429
            );
        }
        $password = $this->request->postStr('password');
        // Hashing stops reading at a NUL byte, so "right-password\0junk" would match "right-password".
        $ok = !str_contains($password, "\0") && $this->auth->attempt($email, $password, $this->request->ip);
        $this->guard->settle($email, $this->request->ip, $ok);
        if ($ok) {
            return Response::redirect('/');
        }
        return $this->loginView('Wrong email or password');
    }

    /** The login page, with the provider buttons and whatever error applies. */
    private function loginView(?string $error): string
    {
        return $this->view->render('auth/login', [
            'title' => 'Log In',
            'csrf' => $this->session->csrfToken(),
            'error' => $error,
            'providers' => $this->oauth->enabled(),
        ]);
    }

    #[AuthAttr] #[Post]
    public function logout(): Response
    {
        $this->auth->logout();
        return Response::redirect('/');
    }

    public function forgot(): string
    {
        return $this->view->render('auth/forgot', ['title' => 'Reset Password', 'sent' => false]);
    }

    #[Post]
    public function remind(): string
    {
        $email = $this->request->postStr('email');
        $token = $this->auth->createReset($email, $this->request->ip);
        if ($token !== null) {
            $url = rtrim((string) $this->app->config('base_url', 'http://localhost:8080'), '/') . "/auth/reset/{$token}";
            // Sent after the response: only existing accounts get mail, so sending here
            // would make a known email answer slower. runDeferred() logs a failed send;
            // the visitor never sees it.
            $this->app->defer(fn () => $this->mailer->send($email, 'Reset your password',
                "Someone (hopefully you) asked to reset the password for this address.\n\n"
                . "Reset link (valid 30 minutes):\n{$url}\n\nIf this wasn't you, ignore this email."));
        }
        // Same page whether the account exists or not, no enumeration.
        return $this->view->render('auth/forgot', ['title' => 'Reset Password', 'sent' => true]);
    }

    public function reset(string $token): string
    {
        return $this->resetView($token, null);
    }

    #[Post]
    public function confirm(): Response|string
    {
        $token = $this->request->postStr('token');
        $password = $this->request->postStr('password');
        // The link names the account; an unknown link is refused below, after the password rules.
        $email = (string) ($this->db->one('SELECT email FROM password_resets WHERE token_hash = ?', [hash('sha256', $token)])['email'] ?? '');
        if (($problem = self::passwordProblem($password, $email)) !== null) {
            return new Response($this->resetView($token, $problem), 422);
        }
        if (str_contains($password, "\0")) { // password_hash() throws on it: a 500, not a form error
            return new Response($this->resetView($token, 'Password cannot contain a NUL byte.'), 422);
        }
        if (!$this->auth->resetPassword($token, $password)) {
            return new Response($this->resetView($token, 'That reset link is invalid or has expired, request a new one.'), 422);
        }
        return Response::redirect('/auth/login');
    }

    private function resetView(string $token, ?string $error): string
    {
        return $this->view->render('auth/reset', ['title' => 'Choose a New Password', 'token' => $token, 'error' => $error, 'min' => self::MIN_PASSWORD]);
    }
}

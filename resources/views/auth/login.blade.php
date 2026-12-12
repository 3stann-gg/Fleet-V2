<!doctype html>
<html lang="en">
  <head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <title>Sign In | HIMS Fleet</title>
    <link rel="icon" href="{{ asset('assets/images/brand/favicon.svg') }}">
    <link
      href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.7/dist/css/bootstrap.min.css" integrity="sha384-LN+7fdVzj6u52u30Kp6M/trliBMCMKTyK833zpbD+pXdCLuTusPj697FH4R/5mcr" crossorigin="anonymous"
      rel="stylesheet"
    />
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/@phosphor-icons/web@2.1.2/src/regular/style.css" integrity="sha384-6p9AefaqUhEVheRlj1mpAkbngHXy9mbYMrIdcIt4Jlc9lOLIablJq3bBsLOjGwZ7" crossorigin="anonymous" />
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/@phosphor-icons/web@2.1.2/src/fill/style.css" integrity="sha384-pPVoXE8ft+zxKtxIDDI7SfTK6y95NHm4qa+hKEg/hs8VkjW5IP+9/dGOPCbDpUPl" crossorigin="anonymous" />
    <script src="{{ asset('assets/js/core/theme-boot.js') }}"></script>
    <!--<script src="{{ asset('assets/js/core/auth-boot.js') }}"></script>-->
    <link rel="stylesheet" href="{{ asset('assets/css/style.css') }}">
  </head>

  <body data-page="login" class="login-body fleet-auth">
    <main class="login-page">
      <svg class="fleet-auth-pulse" viewBox="0 0 1200 160" preserveAspectRatio="none" aria-hidden="true"><path d="M0 88H300L324 68L346 108L372 24L400 140L426 88H720L742 70L764 104L790 42L818 126L842 88H1200" /></svg>
      <div class="login-shell">
        <aside class="fleet-auth-story" aria-label="HIMS Fleet">
          <div class="fleet-auth-wordmark"><img src="{{ asset('assets/images/brand/hims-fleet-mark.svg') }}" alt="" width="38" height="38"><span>HIMS Fleet<small>HOSPITAL OPERATIONS SUITE</small></span></div>
          <div class="fleet-auth-message"><span class="fleet-auth-eyebrow">CONNECTED CARE. COORDINATED TRANSPORT.</span><h2>Every journey supports better care.</h2><p>One workspace for your fleet, transport teams and hospital operations.</p></div>
          <svg class="fleet-auth-hospital" viewBox="0 0 400 260" aria-hidden="true"><g fill="none" stroke="currentColor" stroke-width="2"><path d="M34 242V106H130V36H270V106H366V242ZM130 106V242M270 106V242M18 242H382M179 242V190H221V242"/><path d="M192 57H208V69H220V85H208V97H192V85H180V69H192Z"/><path d="M57 132H106M57 160H106M57 188H106M294 132H343M294 160H343M294 188H343M153 123H177M190 123H214M227 123H251M153 152H177M190 152H214M227 152H251"/></g></svg>
          <p class="fleet-auth-assurance"><i class="ph ph-shield-check" aria-hidden="true"></i> Secure access for authorized staff</p>
        </aside>
        <div class="fleet-auth-form-panel">
        <div class="login-brand">
          <div class="login-brand-mark" aria-hidden="true">
            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 32 32" fill="none">
              <path
                fill="currentColor"
                fill-rule="evenodd"
                d="M13.25 3.5h5.5c.97 0 1.75.78 1.75 1.75v5.75h5.75c.97 0 1.75.78 1.75 1.75v5.5c0 .97-.78 1.75-1.75 1.75H20.5v5.75c0 .97-.78 1.75-1.75 1.75h-5.5c-.97 0-1.75-.78-1.75-1.75V20h-5.75c-.97 0-1.75-.78-1.75-1.75v-5.5c0-.97.78-1.75 1.75-1.75H11.5V5.25c0-.97.78-1.75 1.75-1.75zm2.75 4.75a1.85 1.85 0 1 0 0 3.7 1.85 1.85 0 0 0 0-3.7zM14.2 12.8h3.6c.72 0 1.3.58 1.3 1.3v2.55c0 .2-.08.4-.22.54l-1.48 1.48c-.14.14-.34.22-.54.22h-1.72c-.2 0-.4-.08-.54-.22l-1.48-1.48a.77.77 0 0 1-.22-.54V14.1c0-.72.58-1.3 1.3-1.3z"
              />
              <path
                fill="currentColor"
                d="M24.1 7.2c2.9.2 5.1 2.2 5.5 4.9-.4.15-1.05.3-1.85.35-1.95.12-3.55-.95-4.15-2.55-.35-.9-.3-1.85.05-2.7z"
              />
            </svg>
          </div>
          <div>
            <h1>HIMS Fleet</h1>
            <p>Fleet &amp; Transportation Management</p>
          </div>
        </div>

        <section class="login-card card" aria-labelledby="loginHeading">
          <div class="fleet-auth-heading"><h2 id="loginHeading">Staff Sign In</h2><span>Secured Access</span></div>
          <p class="login-lead">
              Sign in with your HIMS Fleet account to continue.
          </p>

          <p class="login-field-error" id="loginFormError" hidden role="alert"></p>

          <form
              class="login-form"
              id="loginForm"
              method="POST"
              action="{{ route('login') }}"
              novalidate
          >
            @csrf
            <div class="form-group">
                <label for="loginEmail">
                    Email
                </label>

                <div class="fleet-auth-input"><i class="ph ph-envelope-simple" aria-hidden="true"></i><input
                    type="email"
                    id="loginEmail"
                    name="email"
                    value="{{ old('email') }}"
                    autocomplete="username"
                    required
                    autofocus
                    maxlength="120"
                    placeholder="Enter email"
                    @class([
                        'is-invalid' => $errors->has('email'),
                    ])
                /></div>

                <p
                    class="login-field-error"
                    id="loginEmailError"
                    @if (!$errors->has('email')) hidden @endif
                >
                    @error('email')
                        {{ $message }}
                    @enderror
                </p>
            </div>

            <div class="form-group">
                <label for="loginPassword">
                    Password
                </label>

                <div class="login-password-wrapper">
                    <i class="ph ph-lock-key fleet-auth-leading" aria-hidden="true"></i>
                    <input
                        type="password"
                        id="loginPassword"
                        name="password"
                        autocomplete="current-password"
                        required
                        maxlength="120"
                        placeholder="Enter password"
                        @class([
                            'is-invalid' => $errors->has('password'),
                        ])
                    />

                    <button
                        type="button"
                        class="login-password-toggle"
                        id="loginPasswordToggle"
                        aria-label="Show password"
                        aria-controls="loginPassword"
                    >
                        <i
                            class="ph ph-eye-slash"
                            aria-hidden="true"
                        ></i>
                    </button>
                </div>

                <p
                    class="login-field-error"
                    id="loginPasswordError"
                    @if (!$errors->has('password')) hidden @endif
                >
                    @error('password')
                        {{ $message }}
                    @enderror
                </p>
            </div>

            <div class="login-row">
              <label class="login-remember">
                <!--<input type="checkbox" id="loginRemember" name="remember" />
                Remember me-->
              </label>
              @if (Route::has('password.request'))
              <a href="{{ route('password.request') }}" class="login-forgot">
                  Forgot password?
              </a>
              @endif
            </div>

            <button type="submit" class="btn-primary login-submit" id="loginSubmitBtn">
              Sign In
            </button>
          </form>
        </section>

        <footer class="login-footer">
            <p>Hospital Operations Suite · Fleet &amp; Transportation Management</p>
        </footer>
        </div>
      </div>
    </main>

    <div id="toast"></div>

    <!--<script src="/assets/js/auth/login.js"></script>-->
    <script src="{{ asset('assets/js/core/toast.js') }}"></script>
    <script src="{{ asset('assets/js/core/main.js') }}"></script>
    <script src="{{ asset('assets/js/auth/login.js') }}"></script>

    <script>
        document.addEventListener("DOMContentLoaded", function () {
            if (typeof applyEarlyTheme === "function") {
                applyEarlyTheme();
            }

            if (typeof initToast === "function") {
                initToast();
            }

            const host = document.getElementById("toast");

            if (
                host &&
                !document.getElementById("toastContainer")
            ) {
                const box = document.createElement("div");

                box.id = "toastContainer";
                box.className = "toast-container";

                host.appendChild(box);
            }

            @if ($errors->any())
                if (typeof showToast === "function") {
                    showToast(
                        @json($errors->first()),
                        "error"
                    );
                }
            @endif

            @if (session('status'))
                if (typeof showToast === "function") {
                    showToast(
                        @json(session('status')),
                        "success"
                    );
                }
            @endif
        });
    </script>
  </body>
</html>

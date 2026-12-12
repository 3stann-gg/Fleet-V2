<!doctype html>
<html lang="en">

<head>
    <meta charset="UTF-8" />

    <meta
        name="viewport"
        content="width=device-width, initial-scale=1.0"
    />

    <title>Two-Factor Authentication | HIMS Fleet</title>

    <link
        rel="icon"
        href="{{ asset('assets/images/brand/favicon.svg') }}"
    >

    <link
        href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.7/dist/css/bootstrap.min.css" integrity="sha384-LN+7fdVzj6u52u30Kp6M/trliBMCMKTyK833zpbD+pXdCLuTusPj697FH4R/5mcr" crossorigin="anonymous"
        rel="stylesheet"
    />

    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/@phosphor-icons/web@2.1.2/src/regular/style.css" integrity="sha384-6p9AefaqUhEVheRlj1mpAkbngHXy9mbYMrIdcIt4Jlc9lOLIablJq3bBsLOjGwZ7" crossorigin="anonymous" />
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/@phosphor-icons/web@2.1.2/src/fill/style.css" integrity="sha384-pPVoXE8ft+zxKtxIDDI7SfTK6y95NHm4qa+hKEg/hs8VkjW5IP+9/dGOPCbDpUPl" crossorigin="anonymous" />

    <script src="{{ asset('assets/js/core/theme-boot.js') }}"></script>

    <link
        rel="stylesheet"
        href="{{ asset('assets/css/style.css') }}"
    >
</head>

<body data-page="two-factor" class="login-body fleet-auth fleet-otp">
<main class="login-page">
    <svg class="fleet-auth-pulse" viewBox="0 0 1200 160" preserveAspectRatio="none" aria-hidden="true"><path d="M0 88H300L324 68L346 108L372 24L400 140L426 88H720L742 70L764 104L790 42L818 126L842 88H1200" /></svg>
    <div class="login-shell">
        <section class="login-card card" aria-labelledby="twoFactorHeading">
            <div class="fleet-auth-heading">
                <h2 id="twoFactorHeading">Verify Your Identity</h2>
                <span>SECURED ACCESS</span>
            </div>
            <p class="login-lead">Enter the 6-digit code sent to your registered email.</p>

            <form method="POST" action="{{ route('two-factor.verify') }}" class="login-form" id="twoFactorForm" novalidate>
                @csrf
                <div class="form-group">
                    <label for="twoFactorCode">Verification Code</label>
                    <div class="fleet-otp-input-wrap">
                        <i class="ph ph-shield-check" aria-hidden="true"></i>
                        <input type="text" id="twoFactorCode" name="code"
                            class="two-factor-code-input @error('code') is-invalid @enderror"
                            inputmode="numeric" autocomplete="one-time-code" maxlength="6"
                            pattern="[0-9]{6}" placeholder="000000" required autofocus
                            aria-describedby="twoFactorCodeError twoFactorExpiry"
                            @if ($errors->has('code')) aria-invalid="true" @endif
                        >
                    </div>
                    <p class="login-field-error" id="twoFactorCodeError" role="alert" @if (!$errors->has('code')) hidden @endif>
                        @error('code') {{ $message }} @enderror
                    </p>
                </div>
                <div class="two-factor-expiry" id="twoFactorExpiry">
                    <span>Code expires in</span>
                    <strong id="twoFactorCountdown" class="two-factor-expiry-time">{{ $expiresAt ? gmdate('i:s', max(0, $expiresAt->timestamp - now()->timestamp)) : 'Expired' }}</strong>
                </div>
                <button type="submit" class="btn-primary login-submit" id="twoFactorSubmitBtn">Verify Code</button>
            </form>

            <div class="fleet-otp-divider"><span>Didn't receive the code?</span></div>
            <form method="POST" action="{{ route('two-factor.resend') }}" class="two-factor-secondary" id="twoFactorResendForm">
                @csrf
                <button type="submit" class="two-factor-resend" id="twoFactorResendBtn" @if (($resendCooldown ?? 0) > 0) disabled @endif>
                    <span id="twoFactorResendText">@if (($resendCooldown ?? 0) > 0) Resend available in {{ $resendCooldown }}s @else Resend Code @endif</span>
                </button>
            </form>
            <div class="two-factor-footer">
                <a href="{{ route('login') }}" class="two-factor-cancel"><i class="ph ph-arrow-left" aria-hidden="true"></i><span>Back to Sign In</span></a>
            </div>
            <footer class="login-footer"><p>HIMS Fleet · Secure staff verification</p></footer>
        </section>
    </div>
</main>

<div id="toast"></div>


<script src="{{ asset('assets/js/core/toast.js') }}"></script>

<script src="{{ asset('assets/js/core/main.js') }}"></script>


<script>
    document.addEventListener(
        "DOMContentLoaded",
        function () {

            if (
                typeof applyEarlyTheme === "function"
            ) {
                applyEarlyTheme();
            }

            if (
                typeof initToast === "function"
            ) {
                initToast();
            }

            const host =
                document.getElementById("toast");

            if (
                host &&
                !document.getElementById(
                    "toastContainer"
                )
            ) {
                const box =
                    document.createElement(
                        "div"
                    );

                box.id =
                    "toastContainer";

                box.className =
                    "toast-container";

                host.appendChild(box);
            }


            @if ($errors->any())
                if (
                    typeof showToast ===
                    "function"
                ) {
                    showToast(
                        @json($errors->first()),
                        "error"
                    );
                }
            @endif


            @if (session('status'))
                if (
                    typeof showToast ===
                    "function"
                ) {
                    showToast(
                        @json(session('status')),
                        "success"
                    );
                }
            @endif

            const codeInput = document.getElementById("twoFactorCode");
            codeInput?.addEventListener("input", function () {
                this.value = this.value.replace(/[^0-9]/g, "").slice(0, 6);
            });
            const form = document.getElementById("twoFactorForm");
            const button = document.getElementById("twoFactorSubmitBtn");
            form?.addEventListener("submit", function (event) {
                if (!codeInput || !/^[0-9]{6}$/.test(codeInput.value)) {
                    event.preventDefault();
                    codeInput?.focus();
                    if (typeof showToast === "function") {
                        showToast("Please enter all 6 digits of the verification code.", "error");
                    }
                    return;
                }
                if (button) {
                    button.disabled = true;
                    button.setAttribute("aria-busy", "true");
                    button.textContent = "Verifying…";
                }
            });

            /*
            * 2-minute client-side countdown.
            *
            * Server-side expiry remains the
            * actual security check.
            */
            const countdown =
                document.getElementById(
                    "twoFactorCountdown"
                );

            const expiresAt =
                @json(
                    $expiresAt?->timestamp
                        ? $expiresAt->timestamp * 1000
                        : null
                );

            let countdownTimer = null;

            if (
                countdown
            ) {
                function updateCountdown() {

                    if (!expiresAt) {
                        countdown.textContent = "Expired";
                        countdown.classList.add("is-expired");
                        return;
                    }

                    const remaining =
                        Math.max(
                            0,
                            expiresAt - Date.now()
                        );

                    const totalSeconds =
                        Math.floor(
                            remaining / 1000
                        );

                    const minutes =
                        Math.floor(
                            totalSeconds / 60
                        );

                    const seconds =
                        totalSeconds % 60;

                    countdown.textContent =
                        String(minutes)
                            .padStart(2, "0") +
                        ":" +
                        String(seconds)
                            .padStart(2, "0");

                    if (totalSeconds <= 0) {

                        countdown.textContent =
                            "Expired";

                        countdown.classList.add(
                            "is-expired"
                        );

                        if (countdownTimer) {
                            clearInterval(
                                countdownTimer
                            );

                            countdownTimer = null;
                        }
                    }
                }

                updateCountdown();

                if (expiresAt) {
                    countdownTimer =
                        setInterval(
                            updateCountdown,
                            1000
                        );
                }
            }

            const resendButton =
                document.getElementById(
                    "twoFactorResendBtn"
                );

            const resendText =
                document.getElementById(
                    "twoFactorResendText"
                );

            const resendCooldown =
                Number(
                    @json($resendCooldown ?? 0)
                );
            const resendDeadline = Date.now() +
                (Number.isFinite(resendCooldown) ? Math.max(0, resendCooldown) : 0) * 1000;
            let resendTimer = null;
            let resendSubmitting = false;

            function updateResendState() {
                const remaining = Math.max(0, Math.ceil((resendDeadline - Date.now()) / 1000));
                resendButton.disabled = resendSubmitting || remaining > 0;
                resendText.textContent = resendSubmitting ? "Sending…" :
                    remaining > 0 ? `Resend available in ${remaining}s` : "Resend Code";
                if (remaining === 0 && resendTimer !== null) {
                    clearInterval(resendTimer);
                    resendTimer = null;
                }
            }

            if (
                resendButton &&
                resendText
            ) {
                const resendForm = document.getElementById("twoFactorResendForm");
                if (resendForm?.dataset.resendInitialized === "true") return;
                if (resendForm) resendForm.dataset.resendInitialized = "true";
                updateResendState();
                if (resendDeadline > Date.now()) {
                    resendTimer =
                        setInterval(
                            updateResendState,
                            1000
                        );
                }
                resendForm?.addEventListener("submit", function (event) {
                    if (resendSubmitting || Date.now() < resendDeadline) {
                        event.preventDefault();
                        updateResendState();
                        return;
                    }
                    resendSubmitting = true;
                    updateResendState();
                });
            }

        }
    );
</script>

</body>
</html>

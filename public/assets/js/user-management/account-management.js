let accountManagementTrigger = null;
let accountDirectoryUsers = [];
let accountManagementSelectedUserId = null;

function getAccountDisplayName(user) {
    return (
        user.name ||
        `${user.first_name || ""} ${user.last_name || ""}`.trim() ||
        user.email ||
        "User"
    );
}

function getAccountRoleLabel(role) {
    const roleLabels = {
        fleet_manager: "Fleet Manager (Admin)",
        it_admin: "IT Admin (Super Admin)",
        dispatcher: "Dispatcher",
        driver: "Driver",
        maintenance: "Maintenance",
        department_head: "Department Head",
        finance: "Finance (retired)",
    };

    return roleLabels[role] || "Unassigned";
}

function buildSelectedAccountIdentity(user) {
    if (!user) {
        return "";
    }

    return `
        <div class="account-selected-user" aria-label="Selected user account">
            <i class="ph ph-user-circle" aria-hidden="true"></i>
            <div>
                <span>Selected user</span>
                <strong>${escapeAccountHtml(getAccountDisplayName(user))}</strong>
                <small>
                    ${escapeAccountHtml(user.email || "No email")}
                    &middot;
                    ${escapeAccountHtml(getAccountRoleLabel(user.role))}
                </small>
            </div>
        </div>
    `;
}

function isCurrentManagedAccount(userId) {
    return String(userId) === document.getElementById("userManagementPage")?.dataset.currentAccountId;
}

function isLastActiveItAdmin(user, users = accountDirectoryUsers) {
    return user.role === "it_admin" && user.status === "active" &&
        !users.some((other) => String(other.id) !== String(user.id) && other.role === "it_admin" && other.status === "active");
}

function renderAccountDirectory(users) {
    const tableBody = document.getElementById("userManagementTableBody");
    const status = document.getElementById("userManagementTableStatus");
    if (!tableBody) {
        return;
    }

    if (!users.length) {
        tableBody.innerHTML = `
            <tr>
                <td colspan="4" class="settings-empty-state">
                    No user accounts are available.
                </td>
            </tr>
        `;
        if (status) {
            status.textContent = "No user accounts found.";
        }
        return;
    }

    tableBody.innerHTML = users
        .map((user) => {
            const displayName = getAccountDisplayName(user);
            const statusValue = String(user.status || "inactive").toLowerCase();
            const statusLabel =
                statusValue === "active" ? "Active" : "Inactive";
            const isSelf = isCurrentManagedAccount(user.id);
            const isLastAdmin = isLastActiveItAdmin(user, users);
            const isRetired = user.role === "finance";

            return `
                <tr>
                    <td>
                        <div class="user-management-identity">
                            <strong>${escapeAccountHtml(displayName)}</strong>
                            <span>${escapeAccountHtml(user.email || "No email")}</span>
                        </div>
                    </td>
                    <td class="user-management-role">
                        <span class="status-chip status-chip--neutral">
                            ${escapeAccountHtml(getAccountRoleLabel(user.role))}
                        </span>
                    </td>
                    <td class="user-management-status">
                        <span class="status-badge ${statusValue === "active" ? "active" : "inactive"}">
                            ${statusLabel}
                        </span>
                    </td>
                    <td>
                        <div class="user-management-actions">
                            <button
                                type="button"
                                class="action-btn"
                                data-account-directory-action="update"
                                data-user-id="${user.id}"
                                aria-label="Edit ${escapeAccountHtml(displayName)}"
                                title="Edit account"
                                ${isRetired ? "disabled" : ""}
                            >
                                <i class="ph ph-pencil-simple" aria-hidden="true"></i>
                                <span>Edit</span>
                            </button>
                            <button
                                type="button"
                                class="action-btn action-btn--security"
                                data-account-directory-action="reset_password"
                                data-user-id="${user.id}"
                                aria-label="Reset password for ${escapeAccountHtml(displayName)}"
                                title="Reset password"
                                ${isSelf || isRetired ? "disabled" : ""}
                            >
                                <i class="ph ph-key" aria-hidden="true"></i>
                                <span>Reset Password</span>
                            </button>
                            <button
                                type="button"
                                class="action-btn action-btn--danger"
                                data-account-directory-action="delete"
                                data-user-id="${user.id}"
                                aria-label="Deactivate ${escapeAccountHtml(displayName)}"
                                title="Deactivate account"
                                ${isSelf || isLastAdmin ? "disabled" : ""}
                            >
                                <i class="ph ph-user-minus" aria-hidden="true"></i>
                                <span>Deactivate</span>
                            </button>
                        </div>
                        ${isSelf || isLastAdmin ? `<small class="user-management-protection">
                            ${isSelf ? "Use Profile to change your password. You cannot deactivate your own account." : ""}
                            ${isLastAdmin ? "Last active IT Admin." : ""}
                        </small>` : ""}
                    </td>
                </tr>
            `;
        })
        .join("");

    if (status) {
        status.textContent = `${users.length} user account${users.length === 1 ? "" : "s"} shown.`;
    }
}

async function refreshAccountDirectory() {
    const tableBody = document.getElementById("userManagementTableBody");
    const status = document.getElementById("userManagementTableStatus");
    if (!tableBody) {
        return;
    }

    try {
        const response = await fetch("/settings/accounts", {
            headers: { Accept: "application/json" },
            credentials: "same-origin",
        });
        const data = await response.json();
        if (!response.ok) {
            throw new Error(data?.message || "Unable to load accounts.");
        }
        accountDirectoryUsers = Array.isArray(data?.users) ? data.users : [];
        renderAccountDirectory(accountDirectoryUsers);
    } catch (error) {
        console.error("LOAD ACCOUNT DIRECTORY ERROR:", error);
        tableBody.innerHTML = `
            <tr>
                <td colspan="4" class="settings-empty-state">
                    Unable to load user accounts.
                </td>
            </tr>
        `;
        if (status) {
            status.textContent = "Account directory could not be loaded.";
        }
    }
}

async function openAccountDirectoryAction(action, userId, trigger) {
    accountManagementSelectedUserId = String(userId);
    openAccountManagementModal({ currentTarget: trigger });
    const actionSelect = document.getElementById("accountManagementAction");
    if (!actionSelect) {
        return;
    }

    actionSelect.value = action;
    if (action === "update") {
        await renderAccountUpdateForm(accountManagementSelectedUserId);
    } else if (action === "reset_password") {
        await renderAccountResetPasswordForm(accountManagementSelectedUserId);
    } else if (action === "delete") {
        await renderAccountDeleteForm(accountManagementSelectedUserId);
    }
}

function getAccountManagementModal() {
    return document.getElementById("accountManagementModal");
}

function openAccountManagementModal(event = null) {
    const modal = getAccountManagementModal();
    if (!modal) {
        return;
    }
    if (!event?.currentTarget?.matches?.("[data-account-directory-action]")) {
        accountManagementSelectedUserId = null;
    }
    accountManagementTrigger =
        event?.currentTarget ||
        document.activeElement ||
        document.getElementById("openAccountManagementModal");
    modal.classList.add("show");
    modal.setAttribute("aria-hidden", "false");
    document.body.style.overflow = "hidden";
    requestAnimationFrame(() => {
        document.getElementById("accountManagementAction")?.focus();
    });
}

function closeAccountManagementModal() {
    const modal = getAccountManagementModal();
    if (!modal) {
        return;
    }
    if (modal.contains(document.activeElement)) {
        document.activeElement?.blur();
    }
    modal.classList.remove("show");
    modal.setAttribute("aria-hidden", "true");
    document.body.style.overflow = "";
    const actionSelect = document.getElementById("accountManagementAction");
    if (actionSelect) {
        actionSelect.value = "";
    }
    const content = document.getElementById("accountManagementContent");
    if (content) {
        content.innerHTML = `
            <div class="settings-empty-state">
                <i
                    class="ph ph-user-gear"
                    aria-hidden="true"
                ></i>
                <p>
                    Select an account action to continue.
                </p>
            </div>
        `;
    }

    requestAnimationFrame(() => {
        if (
            accountManagementTrigger &&
            document.body.contains(accountManagementTrigger)
        ) {
            accountManagementTrigger.focus();
        }
        accountManagementTrigger = null;
        accountManagementSelectedUserId = null;
    });
}

function initAccountManagementModal() {
    const modal = getAccountManagementModal();
    if (!modal || modal.dataset.initialized === "true") {
        return;
    }
    modal.dataset.initialized = "true";
    document
        .getElementById("openAccountManagementModal")
        ?.addEventListener("click", openAccountManagementModal);
    document
        .getElementById("closeAccountManagementModal")
        ?.addEventListener("click", closeAccountManagementModal);
    modal.addEventListener("click", (event) => {
        if (event.target === modal) {
            closeAccountManagementModal();
        }
    });
    document.addEventListener("keydown", (event) => {
        if (event.key === "Escape" && modal.classList.contains("show")) {
            closeAccountManagementModal();
        }
    });
    const actionSelect = document.getElementById("accountManagementAction");
    actionSelect?.addEventListener("change", () => {
        const action = actionSelect.value;
        if (action === "create") {
            renderAccountCreateForm();
            return;
        }
        if (action === "update") {
            renderAccountUpdateForm(accountManagementSelectedUserId);
            return;
        }
        if (action === "reset_password") {
            renderAccountResetPasswordForm(accountManagementSelectedUserId);
            return;
        }
        if (action === "delete") {
            renderAccountDeleteForm(accountManagementSelectedUserId);
            return;
        }
        const content = document.getElementById("accountManagementContent");
        if (content) {
            content.innerHTML = `
                <div class="settings-empty-state">
                    <i
                        class="ph ph-user-gear"
                        aria-hidden="true"
                    ></i>

                    <p>
                        Select an account action to continue.
                    </p>
                </div>
            `;
        }
    });

    document
        .getElementById("userManagementTableBody")
        ?.addEventListener("click", (event) => {
            const button = event.target.closest(
                "[data-account-directory-action]",
            );
            if (!button) {
                return;
            }
            openAccountDirectoryAction(
                button.dataset.accountDirectoryAction,
                button.dataset.userId,
                button,
            );
        });

    refreshAccountDirectory();
}

async function renderAccountUpdateForm(selectedUserId = null) {
    const content = document.getElementById("accountManagementContent");
    if (!content) {
        return;
    }

    if (selectedUserId) {
        content.innerHTML = `
            <div id="updateAccountFormContainer">
                <div class="settings-empty-state">
                    <i class="ph ph-spinner" aria-hidden="true"></i>
                    <p>Loading account...</p>
                </div>
            </div>
        `;
        await loadUpdateAccountForm(selectedUserId);
        return;
    }

    content.innerHTML = `
        <div class="settings-empty-state">
            <i class="ph ph-spinner" aria-hidden="true"></i>
            <p>Loading user accounts...</p>
        </div>
    `;

    try {
        const response = await fetch("/settings/accounts", {
            headers: {
                Accept: "application/json",
            },
            credentials: "same-origin",
        });
        const data = await response.json();
        if (!response.ok) {
            throw new Error(data?.message || "Unable to load accounts.");
        }
        const users = Array.isArray(data?.users) ? data.users : [];
        const options = users
            .filter((user) => user.role !== "finance")
            .map((user) => {
                const name =
                    user.name ||
                    `${user.first_name || ""} ${user.last_name || ""}`.trim() ||
                    user.email;

                return `
                        <option value="${user.id}">
                            ${escapeAccountHtml(name)}
                            — ${escapeAccountHtml(user.email || "")}
                        </option>
                    `;
            })
            .join("");

        content.innerHTML = `
            <div class="form-grid">
                <div class="form-group full-width">
                    <label for="updateAccountUser">
                        Select User *
                    </label>

                    <select id="updateAccountUser">
                        <option value="">
                            Select user account
                        </option>

                        ${options}
                    </select>
                </div>
            </div>

            <div id="updateAccountFormContainer"></div>
        `;
        document
            .getElementById("updateAccountUser")
            ?.addEventListener("change", async (event) => {
                const userId = event.target.value;
                if (!userId) {
                    document.getElementById(
                        "updateAccountFormContainer",
                    ).innerHTML = "";
                    return;
                }
                await loadUpdateAccountForm(userId);
            });
    } catch (error) {
        console.error("LOAD ACCOUNTS ERROR:", error);
        content.innerHTML = `
            <div class="settings-empty-state">
                <p>
                    Unable to load user accounts.
                </p>
            </div>
        `;
        window.showToast?.(
            error?.message || "Unable to load user accounts.",
            "error",
        );
    }
}

async function renderAccountResetPasswordForm(selectedUserId = null) {
    const content = document.getElementById("accountManagementContent");
    if (!content) {
        return;
    }
    if (selectedUserId && isCurrentManagedAccount(selectedUserId)) {
        content.innerHTML = '<p class="settings-note">Use your profile security settings to change your own password.</p>';
        return;
    }
    content.innerHTML = `
        <div class="settings-empty-state">
            <i class="ph ph-spinner" aria-hidden="true"></i>
            <p>Loading user accounts...</p>
        </div>
    `;
    try {
        const response = await fetch("/settings/accounts", {
            headers: {
                Accept: "application/json",
            },
            credentials: "same-origin",
        });
        const data = await response.json();
        if (!response.ok) {
            throw new Error(data?.message || "Unable to load accounts.");
        }
        const users = Array.isArray(data?.users) ? data.users : [];
        const eligibleUsers = users.filter((user) => user.role !== "finance");
        const selectedUser = selectedUserId
            ? eligibleUsers.find((user) => String(user.id) === String(selectedUserId))
            : null;
        if (selectedUserId && !selectedUser) {
            throw new Error("The selected user account is no longer available.");
        }
        const options = eligibleUsers
            .map((user) => {
                const name =
                    user.name ||
                    `${user.first_name || ""} ${user.last_name || ""}`.trim() ||
                    user.email;

                return `
                        <option value="${user.id}" ${isCurrentManagedAccount(user.id) ? "disabled" : ""}>
                            ${escapeAccountHtml(name)}
                            — ${escapeAccountHtml(user.email || "")}
                        </option>
                    `;
            })
            .join("");

        content.innerHTML = `
            <form
                id="resetUserPasswordForm"
                ${selectedUser ? `data-user-id="${selectedUser.id}"` : ""}
            >
                ${buildSelectedAccountIdentity(selectedUser)}
                <section class="account-form-section" aria-labelledby="resetAccountSecurityHeading">
                    <div class="account-form-section-heading">
                        <span class="account-form-section-label">Security</span>
                        <h3 id="resetAccountSecurityHeading">Reset account password</h3>
                    </div>

                <div class="form-grid">

                    ${
                        selectedUser
                            ? ""
                            : `
                                <div class="form-group full-width">
                                    <label for="resetPasswordUser">
                                        User Account *
                                    </label>

                                    <select id="resetPasswordUser" required>
                                        <option value="">
                                            Select user account
                                        </option>

                                        ${options}
                                    </select>
                                </div>
                            `
                    }

                    <div class="form-group">
                        <label for="resetAccountPassword">
                            New Password *
                        </label>

                        <div class="account-password-wrapper">
                            <input
                                type="password"
                                id="resetAccountPassword"
                                minlength="8"
                                required
                                autocomplete="new-password"
                            >

                            <button
                                type="button"
                                class="account-password-toggle"
                                data-account-password-toggle="resetAccountPassword"
                                aria-label="Show new password"
                            >
                                <i class="ph ph-eye-slash" aria-hidden="true"></i>
                            </button>
                        </div>
                    </div>

                    <div class="form-group">
                        <label for="resetAccountPasswordConfirmation">
                            Confirm New Password *
                        </label>

                        <div class="account-password-wrapper">
                            <input
                                type="password"
                                id="resetAccountPasswordConfirmation"
                                minlength="8"
                                required
                                autocomplete="new-password"
                            >

                            <button
                                type="button"
                                class="account-password-toggle"
                                data-account-password-toggle="resetAccountPasswordConfirmation"
                                aria-label="Show password confirmation"
                            >
                                <i class="ph ph-eye-slash" aria-hidden="true"></i>
                            </button>
                        </div>
                    </div>

                </div>

                <p class="settings-note account-security-note">
                    The selected user's current password will be replaced.
                </p>
                </section>

                <div class="modal-footer">
                    <button
                        type="button"
                        class="btn-outline"
                        data-account-modal-cancel
                    >
                        Cancel
                    </button>

                    <button
                        type="submit"
                        class="btn-primary"
                        id="resetUserPasswordBtn"
                    >
                        <i class="ph ph-key" aria-hidden="true"></i>
                        Reset Password
                    </button>
                </div>

            </form>
        `;

        initResetUserPasswordForm();
        initAccountModalCancelButtons();
        initAccountPasswordToggles(content);
    } catch (error) {
        console.error("LOAD RESET PASSWORD ACCOUNTS ERROR:", error);

        content.innerHTML = `
            <div class="settings-empty-state">
                <p>
                    Unable to load user accounts.
                </p>
            </div>
        `;

        window.showToast?.(
            error?.message || "Unable to load user accounts.",
            "error",
        );
    }
}

async function renderAccountDeleteForm(selectedUserId = null) {
    const content = document.getElementById("accountManagementContent");

    if (!content) {
        return;
    }

    if (selectedUserId) {
        content.innerHTML = `
            <div id="deleteAccountDetails">
                <div class="settings-empty-state">
                    <i class="ph ph-spinner" aria-hidden="true"></i>
                    <p>Loading account...</p>
                </div>
            </div>
        `;
        await loadDeleteAccountDetails(selectedUserId);
        return;
    }

    content.innerHTML = `
        <div class="settings-empty-state">
            <i class="ph ph-spinner" aria-hidden="true"></i>
            <p>Loading user accounts...</p>
        </div>
    `;

    try {
        const response = await fetch("/settings/accounts", {
            headers: {
                Accept: "application/json",
            },

            credentials: "same-origin",
        });

        const data = await response.json();

        if (!response.ok) {
            throw new Error(data?.message || "Unable to load accounts.");
        }

        const users = Array.isArray(data?.users) ? data.users : [];

        const options = users
            .map((user) => {
                const name =
                    user.name ||
                    `${user.first_name || ""} ${user.last_name || ""}`.trim() ||
                    user.email;

                return `
                        <option value="${user.id}" ${isCurrentManagedAccount(user.id) || isLastActiveItAdmin(user, users) ? "disabled" : ""}>
                            ${escapeAccountHtml(name)}
                            — ${escapeAccountHtml(user.email || "")}
                        </option>
                    `;
            })
            .join("");

        content.innerHTML = `
            <div class="form-grid">
                <div class="form-group full-width">
                    <label for="deleteAccountUser">
                        Select User *
                    </label>

                    <select id="deleteAccountUser">
                        <option value="">
                            Select user account
                        </option>

                        ${options}
                    </select>
                </div>
            </div>

            <div id="deleteAccountDetails"></div>
        `;

        document
            .getElementById("deleteAccountUser")
            ?.addEventListener("change", async (event) => {
                const userId = event.target.value;

                const details = document.getElementById("deleteAccountDetails");

                if (!userId) {
                    if (details) {
                        details.innerHTML = "";
                    }

                    return;
                }

                await loadDeleteAccountDetails(userId);
            });
    } catch (error) {
        console.error("LOAD DELETE ACCOUNTS ERROR:", error);

        content.innerHTML = `
            <div class="settings-empty-state">
                <p>
                    Unable to load user accounts.
                </p>
            </div>
        `;

        window.showToast?.(
            error?.message || "Unable to load user accounts.",
            "error",
        );
    }
}

function escapeAccountHtml(value) {
    return String(value ?? "")
        .replaceAll("&", "&amp;")
        .replaceAll("<", "&lt;")
        .replaceAll(">", "&gt;")
        .replaceAll('"', "&quot;")
        .replaceAll("'", "&#039;");
}

function initAccountPasswordToggles(root = document) {
    root.querySelectorAll("[data-account-password-toggle]").forEach(
        (button) => {
            if (button.dataset.initialized === "true") {
                return;
            }

            button.dataset.initialized = "true";
            const inputId = button.getAttribute("data-account-password-toggle");
            const input = document.getElementById(inputId);
            const icon = button.querySelector("i");
            if (!input) {
                return;
            }

            function syncState() {
                const visible = input.type === "text";
                if (icon) {
                    icon.className = visible ? "ph ph-eye" : "ph ph-eye-slash";
                }
                button.setAttribute(
                    "aria-label",
                    visible ? "Hide password" : "Show password",
                );
            }
            syncState();
            button.addEventListener("click", () => {
                input.type = input.type === "password" ? "text" : "password";
                syncState();
                input.focus();
            });
        },
    );
}

async function loadUpdateAccountForm(userId) {
    const container = document.getElementById("updateAccountFormContainer");
    if (!container) {
        return;
    }
    container.innerHTML = `
        <div class="settings-empty-state">
            <i class="ph ph-spinner" aria-hidden="true"></i>
            <p>Loading account...</p>
        </div>
    `;

    try {
        const response = await fetch(`/settings/accounts/${userId}`, {
            headers: {
                Accept: "application/json",
            },
            credentials: "same-origin",
        });
        const data = await response.json();
        if (!response.ok) {
            throw new Error(data?.message || "Unable to load account.");
        }
        const user = data.user;
        const isDriver = user.role === "driver";
        const roleProtected = isCurrentManagedAccount(user.id) || isLastActiveItAdmin(user);
        container.innerHTML = `
            ${buildSelectedAccountIdentity(user)}
            <form id="updateUserAccountForm">

                <input
                    type="hidden"
                    id="updateAccountId"
                    value="${user.id}"
                >

                <section class="account-form-section" aria-labelledby="updateAccountInformationHeading">
                    <div class="account-form-section-heading">
                        <span class="account-form-section-label">Account information</span>
                        <h3 id="updateAccountInformationHeading">Identity and contact details</h3>
                    </div>

                <div class="form-grid">

                    <div class="form-group">
                        <label for="updateAccountFirstName">
                            First Name *
                        </label>

                        <input
                            type="text"
                            id="updateAccountFirstName"
                            value="${escapeAccountHtml(user.first_name || "")}"
                            ${isDriver ? "readonly" : "required"}
                        >
                    </div>

                    <div class="form-group">
                        <label for="updateAccountMiddleName">
                            Middle Name
                        </label>

                        <input
                            type="text"
                            id="updateAccountMiddleName"
                            value="${escapeAccountHtml(user.middle_name || "")}"
                        >
                    </div>

                    <div class="form-group">
                        <label for="updateAccountLastName">
                            Last Name *
                        </label>

                        <input
                            type="text"
                            id="updateAccountLastName"
                            value="${escapeAccountHtml(user.last_name || "")}"
                            ${isDriver ? "readonly" : "required"}
                        >
                    </div>

                    <div class="form-group">
                        <label for="updateAccountEmail">
                            Email *
                        </label>

                        <input
                            type="email"
                            id="updateAccountEmail"
                            value="${escapeAccountHtml(user.email || "")}"
                            required
                        >
                    </div>

                </div>
                </section>

                <section class="account-form-section" aria-labelledby="updateAccountAccessHeading">
                    <div class="account-form-section-heading">
                        <span class="account-form-section-label">Role / access</span>
                        <h3 id="updateAccountAccessHeading">Operational assignment</h3>
                    </div>

                <div class="form-grid">

                    <div class="form-group">
                        <label for="updateAccountRole">
                            Role *
                        </label>

                        <select
                            id="updateAccountRole"
                            ${isDriver || roleProtected ? "disabled" : ""}
                            required
                        >
                            ${buildAccountRoleOptions(user.role)}
                        </select>
                        ${roleProtected ? '<small class="settings-inline-hint">Your own role and the last active IT Admin role are protected.</small>' : ""}
                    </div>

                    <div class="form-group">
                        <label for="updateAccountDepartment">
                            Department
                        </label>

                        <input
                            type="text"
                            id="updateAccountDepartment"
                            value="${escapeAccountHtml(user.department || "")}"
                        >
                    </div>

                    <div class="form-group">
                        <label for="updateAccountJobTitle">
                            Job Title
                        </label>

                        <input
                            type="text"
                            id="updateAccountJobTitle"
                            value="${escapeAccountHtml(user.job_title || "")}"
                        >
                    </div>

                    <div class="form-group">
                        <label for="updateAccountMobile">
                            Mobile Number
                        </label>

                        <input
                            type="text"
                            id="updateAccountMobile"
                            value="${escapeAccountHtml(user.mobile_number || "")}"
                            ${isDriver ? "readonly" : ""}
                        >
                    </div>

                </div>
                </section>

                ${
                    isDriver
                        ? `
                            <p class="settings-note">
                                Driver name and mobile number are managed through the Driver module.
                            </p>
                        `
                        : ""
                }

                <div class="modal-footer">
                    <button
                        type="button"
                        class="btn-outline"
                        data-account-modal-cancel
                    >
                        Cancel
                    </button>

                    <button
                        type="submit"
                        class="btn-primary"
                        id="updateUserAccountBtn"
                    >
                        <i class="ph ph-floppy-disk" aria-hidden="true"></i>
                        Save Account
                    </button>
                </div>
            </form>
        `;

        initUpdateUserAccountForm(isDriver);
        initAccountModalCancelButtons();
    } catch (error) {
        console.error("LOAD ACCOUNT ERROR:", error);
        container.innerHTML = `
            <div class="settings-empty-state">
                <p>
                    Unable to load account.
                </p>
            </div>
        `;
    }
}

async function loadDeleteAccountDetails(userId) {
    const container = document.getElementById("deleteAccountDetails");
    if (!container) {
        return;
    }
    container.innerHTML = `
        <div class="settings-empty-state">
            <i class="ph ph-spinner" aria-hidden="true"></i>
            <p>Loading account...</p>
        </div>
    `;

    try {
        const response = await fetch(`/settings/accounts/${userId}`, {
            headers: {
                Accept: "application/json",
            },
            credentials: "same-origin",
        });
        const data = await response.json();
        if (!response.ok) {
            throw new Error(data?.message || "Unable to load account.");
        }
        const user = data.user;
        if (isCurrentManagedAccount(user.id) || isLastActiveItAdmin(user)) {
            container.innerHTML = '<p class="settings-note">Your own account and the last active IT Admin cannot be deactivated.</p>';
            return;
        }
        const displayName =
            user.name ||
            `${user.first_name || ""} ${user.last_name || ""}`.trim() ||
            "User";
        const roleLabel = getAccountRoleLabel(user.role);
        container.innerHTML = `
            <div class="account-delete-summary account-danger-zone">

                <div>
                    <strong>
                        ${escapeAccountHtml(displayName)}
                    </strong>

                    <p>
                        ${escapeAccountHtml(user.email || "")}
                    </p>

                    <p>
                        Role:
                        ${escapeAccountHtml(roleLabel)}
                    </p>
                </div>

                ${
                    user.role === "driver"
                        ? `
                            <p class="settings-note">
                                Deactivating this account will not delete
                                the Driver record. The Driver account
                                link will be removed instead.
                            </p>
                        `
                        : ""
                }

                <div class="account-delete-confirmation">
                    <label for="confirmDeleteUserAccount">
                        <input
                            type="checkbox"
                            id="confirmDeleteUserAccount"
                        >

                        <span>
                            I understand that this user account will be deactivated and will no longer be able to sign in.
                        </span>
                    </label>
                </div>

                <div class="modal-footer">
                    <button
                        type="button"
                        class="btn-outline"
                        data-account-modal-cancel
                    >
                        Cancel
                    </button>

                    <button
                        type="button"
                        class="btn-danger"
                        id="deleteUserAccountBtn"
                        data-user-id="${user.id}"
                        disabled
                    >
                        <i class="ph ph-user-minus" aria-hidden="true"></i>
                        Deactivate Account
                    </button>
                </div>

            </div>
        `;

        initDeleteUserAccount();
        initAccountModalCancelButtons();
    } catch (error) {
        console.error("LOAD DELETE ACCOUNT ERROR:", error);

        container.innerHTML = `
            <div class="settings-empty-state">
                <p>
                    Unable to load account.
                </p>
            </div>
        `;
    }
}

function initUpdateUserAccountForm(isDriver) {
    const form = document.getElementById("updateUserAccountForm");
    if (!form || form.dataset.initialized === "true") {
        return;
    }
    form.dataset.initialized = "true";
    form.addEventListener("submit", async (event) => {
        event.preventDefault();
        if (form.dataset.submitting === "true") {
            return;
        }
        if (!form.checkValidity()) {
            form.reportValidity();
            return;
        }
        form.dataset.submitting = "true";
        const userId = document.getElementById("updateAccountId").value;
        const button = document.getElementById("updateUserAccountBtn");
        if (button) {
            button.disabled = true;
            button.textContent = "Saving...";
        }
        try {
            const payload = {
                middle_name: document
                    .getElementById("updateAccountMiddleName")
                    .value.trim(),
                email: document
                    .getElementById("updateAccountEmail")
                    .value.trim(),
                department: document
                    .getElementById("updateAccountDepartment")
                    .value.trim(),
                job_title: document
                    .getElementById("updateAccountJobTitle")
                    .value.trim(),
            };

            if (isDriver) {
                payload.role = "driver";
            } else {
                payload.first_name = document
                    .getElementById("updateAccountFirstName")
                    .value.trim();
                payload.last_name = document
                    .getElementById("updateAccountLastName")
                    .value.trim();
                payload.mobile_number = document
                    .getElementById("updateAccountMobile")
                    .value.trim();
                payload.role =
                    document.getElementById("updateAccountRole").value;
            }

            const response = await fetch(`/settings/accounts/${userId}`, {
                method: "PATCH",
                credentials: "same-origin",
                headers: {
                    "Content-Type": "application/json",
                    Accept: "application/json",
                    "X-CSRF-TOKEN":
                        document.querySelector('meta[name="csrf-token"]')
                            ?.content || "",
                },
                body: JSON.stringify(payload),
            });
            const data = await response.json();
            if (response.status === 422) {
                const error = data?.errors
                    ? Object.values(data.errors).flat()[0]
                    : null;
                window.showToast?.(
                    error ||
                        data?.message ||
                        "Please check the account information.",
                    "error",
                );
                return;
            }
            if (!response.ok) {
                throw new Error(data?.message || "Failed to update account.");
            }
            window.showToast?.(
                data?.message || "User account updated successfully.",
                "success",
            );
            await refreshAccountDirectory();
            await renderAccountUpdateForm(
                accountManagementSelectedUserId || userId,
            );
        } catch (error) {
            console.error("UPDATE ACCOUNT ERROR:", error);
            window.showToast?.(
                error?.message || "Failed to update account.",
                "error",
            );
        } finally {
            form.dataset.submitting = "false";
            if (button) {
                button.disabled = false;
                button.innerHTML =
                    '<i class="ph ph-floppy-disk" aria-hidden="true"></i> Save Account';
            }
        }
    });
}

function initResetUserPasswordForm() {
    const form = document.getElementById("resetUserPasswordForm");
    if (!form || form.dataset.initialized === "true") {
        return;
    }
    form.dataset.initialized = "true";
    form.addEventListener("submit", async (event) => {
        event.preventDefault();
        if (form.dataset.submitting === "true") {
            return;
        }
        if (!form.checkValidity()) {
            form.reportValidity();
            return;
        }
        const userId =
            form.dataset.userId ||
            document.getElementById("resetPasswordUser")?.value ||
            "";
        const password =
            document.getElementById("resetAccountPassword")?.value || "";
        const passwordConfirmation =
            document.getElementById("resetAccountPasswordConfirmation")
                ?.value || "";
        if (!userId) {
            window.showToast?.("Please select a user account.", "error");

            return;
        }

        if (password !== passwordConfirmation) {
            window.showToast?.("Passwords do not match.", "error");

            return;
        }

        form.dataset.submitting = "true";
        const button = document.getElementById("resetUserPasswordBtn");
        if (button) {
            button.disabled = true;
            button.innerHTML = `
                    <i class="ph ph-spinner" aria-hidden="true"></i>
                    Resetting...
                `;
        }

        try {
            const response = await fetch(
                `/settings/accounts/${userId}/reset-password`,
                {
                    method: "POST",
                    credentials: "same-origin",
                    headers: {
                        "Content-Type": "application/json",

                        Accept: "application/json",

                        "X-CSRF-TOKEN":
                            document.querySelector('meta[name="csrf-token"]')
                                ?.content || "",
                    },

                    body: JSON.stringify({
                        password: password,

                        password_confirmation: passwordConfirmation,
                    }),
                },
            );

            const data = await response.json();
            if (response.status === 422) {
                const firstError = data?.errors
                    ? Object.values(data.errors).flat()[0]
                    : null;
                window.showToast?.(
                    firstError || data?.message || "Please check the password.",
                    "error",
                );
                return;
            }

            if (!response.ok) {
                throw new Error(data?.message || "Failed to reset password.");
            }
            window.showToast?.(
                data?.message || "Password reset successfully.",
                "success",
            );
            form.reset();
        } catch (error) {
            console.error("RESET PASSWORD ERROR:", error);
            window.showToast?.(
                error?.message || "Failed to reset password.",
                "error",
            );
        } finally {
            form.dataset.submitting = "false";

            if (button) {
                button.disabled = false;
                button.innerHTML = `
                        <i class="ph ph-key" aria-hidden="true"></i>
                        Reset Password
                    `;
            }
        }
    });
}

function initDeleteUserAccount() {
    const checkbox = document.getElementById("confirmDeleteUserAccount");
    const button = document.getElementById("deleteUserAccountBtn");
    if (!checkbox || !button) {
        return;
    }
    checkbox.addEventListener("change", () => {
        button.disabled = !checkbox.checked;
    });

    button.addEventListener("click", async () => {
        const userId = button.dataset.userId;
        if (!userId || !checkbox.checked) {
            return;
        }
        if (button.dataset.submitting === "true") {
            return;
        }
        button.dataset.submitting = "true";
        button.disabled = true;
        button.innerHTML = `
                <i class="ph ph-spinner" aria-hidden="true"></i>
                Deactivating...
            `;
        try {
            const response = await fetch(`/settings/accounts/${userId}`, {
                method: "DELETE",
                credentials: "same-origin",
                headers: {
                    Accept: "application/json",
                    "X-CSRF-TOKEN":
                        document.querySelector('meta[name="csrf-token"]')
                            ?.content || "",
                },
            });
            const data = await response.json();
            if (response.status === 422) {
                window.showToast?.(
                    data?.message || "Unable to deactivate account.",
                    "error",
                );

                return;
            }
            if (!response.ok) {
                throw new Error(
                    data?.message || "Failed to deactivate account.",
                );
            }
            window.showToast?.(
                data?.message || "User account deactivated successfully.",
                "success",
            );

            await refreshAccountDirectory();
            if (accountManagementSelectedUserId) {
                closeAccountManagementModal();
            } else {
                await renderAccountDeleteForm();
            }
        } catch (error) {
            console.error("DELETE ACCOUNT ERROR:", error);

            window.showToast?.(
                error?.message || "Failed to deactivate account.",
                "error",
            );
        } finally {
            button.dataset.submitting = "false";

            /*
    |--------------------------------------------------------------------------
    | Restore delete button only if it still exists
    |--------------------------------------------------------------------------
    */
            if (document.body.contains(button)) {
                button.disabled = !checkbox.checked;

                button.innerHTML = `
            <i class="ph ph-user-minus" aria-hidden="true"></i>
            Deactivate Account
        `;
            }
        }
    });
}

function initAccountModalCancelButtons() {
    document
        .querySelectorAll("[data-account-modal-cancel]")
        .forEach((button) => {
            if (button.dataset.initialized === "true") {
                return;
            }
            button.dataset.initialized = "true";
            button.addEventListener("click", closeAccountManagementModal);
        });
}

function buildAccountRoleOptions(selectedRole) {
    const roles = [
        ["fleet_manager", "Fleet Manager (Admin)"],
        ["dispatcher", "Dispatcher"],
        ["department_head", "Department Head"],
        ["maintenance", "Maintenance"],
        ["it_admin", "IT Admin (Super Admin)"],
    ];

    if (selectedRole === "driver") {
        roles.push(["driver", "Driver"]);
    }

    return roles
        .map(
            ([value, label]) => `
                <option
                    value="${value}"
                    ${value === selectedRole ? "selected" : ""}
                >
                    ${label}
                </option>
            `,
        )
        .join("");
}

function renderAccountCreateForm() {
    const content = document.getElementById("accountManagementContent");

    if (!content) {
        return;
    }

    content.innerHTML = `
        <form id="createUserAccountForm">
            <section class="account-form-section" aria-labelledby="createAccountInformationHeading">
                <div class="account-form-section-heading">
                    <span class="account-form-section-label">Account information</span>
                    <h3 id="createAccountInformationHeading">Identity and access assignment</h3>
                </div>

            <div class="form-grid">

                <div class="form-group">
                    <label for="accountFirstName">
                        First Name *
                    </label>

                    <input
                        type="text"
                        id="accountFirstName"
                        required
                        maxlength="60"
                    >
                </div>

                <div class="form-group">
                    <label for="accountMiddleName">
                        Middle Name
                    </label>

                    <input
                        type="text"
                        id="accountMiddleName"
                        maxlength="60"
                    >
                </div>

                <div class="form-group">
                    <label for="accountLastName">
                        Last Name *
                    </label>

                    <input
                        type="text"
                        id="accountLastName"
                        required
                        maxlength="60"
                    >
                </div>

                <div class="form-group">
                    <label for="accountEmail">
                        Email *
                    </label>

                    <input
                        type="email"
                        id="accountEmail"
                        required
                        maxlength="120"
                    >
                </div>

                <div class="form-group">
                    <label for="accountRole">
                        Role *
                    </label>

                    <select
                        id="accountRole"
                        required
                    >
                        <option value="">
                            Select Role
                        </option>

                        <option value="fleet_manager">
                            Fleet Manager (Admin)
                        </option>

                        <option value="dispatcher">
                            Dispatcher
                        </option>

                        <option value="department_head">
                            Department Head
                        </option>

                        <option value="maintenance">
                            Maintenance
                        </option>

                        <option value="it_admin">
                            IT Admin (Super Admin)
                        </option>
                    </select>
                </div>

                <div class="form-group">
                    <label for="accountDepartment">
                        Department
                    </label>

                    <input
                        type="text"
                        id="accountDepartment"
                        maxlength="120"
                    >
                </div>

                <div class="form-group">
                    <label for="accountJobTitle">
                        Job Title
                    </label>

                    <input
                        type="text"
                        id="accountJobTitle"
                        maxlength="120"
                    >
                </div>

            </div>
            </section>

            <section class="account-form-section" aria-labelledby="createAccountSecurityHeading">
                <div class="account-form-section-heading">
                    <span class="account-form-section-label">Security</span>
                    <h3 id="createAccountSecurityHeading">Initial password</h3>
                </div>

                <div class="form-grid">

                <div class="form-group">
                    <label for="accountPassword">
                        Password *
                    </label>

                    <div class="account-password-wrapper">
                        <input
                            type="password"
                            id="accountPassword"
                            required
                            minlength="8"
                            autocomplete="new-password"
                        >

                        <button
                            type="button"
                            class="account-password-toggle"
                            data-account-password-toggle="accountPassword"
                            aria-label="Show password"
                        >
                            <i class="ph ph-eye-slash" aria-hidden="true"></i>
                        </button>
                    </div>
                </div>

                <div class="form-group">
                    <label for="accountPasswordConfirmation">
                        Confirm Password *
                    </label>

                    <div class="account-password-wrapper">
                        <input
                            type="password"
                            id="accountPasswordConfirmation"
                            required
                            minlength="8"
                            autocomplete="new-password"
                        >

                        <button
                            type="button"
                            class="account-password-toggle"
                            data-account-password-toggle="accountPasswordConfirmation"
                            aria-label="Show password confirmation"
                        >
                            <i class="ph ph-eye-slash" aria-hidden="true"></i>
                        </button>
                    </div>
                </div>

            </div>
            </section>

            <div class="modal-footer">
                <button
                    type="button"
                    class="btn-outline"
                    data-account-modal-cancel
                >
                    Cancel
                </button>

                <button
                    type="submit"
                    class="btn-primary"
                    id="createUserAccountBtn"
                >
                    <i class="ph ph-user-plus" aria-hidden="true"></i>
                    Create Account
                </button>
            </div>
        </form>
    `;

    initCreateUserAccountForm();
    initAccountModalCancelButtons();
    initAccountPasswordToggles(content);
}

function initCreateUserAccountForm() {
    const form = document.getElementById("createUserAccountForm");
    if (!form || form.dataset.initialized === "true") {
        return;
    }
    form.dataset.initialized = "true";
    form.addEventListener("submit", async (event) => {
        event.preventDefault();
        if (form.dataset.submitting === "true") {
            return;
        }
        if (!form.checkValidity()) {
            form.reportValidity();
            return;
        }
        const password =
            document.getElementById("accountPassword")?.value || "";
        const passwordConfirmation =
            document.getElementById("accountPasswordConfirmation")?.value || "";
        if (password !== passwordConfirmation) {
            window.showToast?.("Passwords do not match.", "error");

            return;
        }
        form.dataset.submitting = "true";
        const submitButton = document.getElementById("createUserAccountBtn");
        if (submitButton) {
            submitButton.disabled = true;

            submitButton.innerHTML = `
                    <i class="ph ph-spinner" aria-hidden="true"></i>
                    Creating...
                `;
        }
        try {
            const response = await fetch("/settings/accounts", {
                method: "POST",
                credentials: "same-origin",
                headers: {
                    "Content-Type": "application/json",
                    Accept: "application/json",
                    "X-CSRF-TOKEN":
                        document.querySelector('meta[name="csrf-token"]')
                            ?.content || "",
                },
                body: JSON.stringify({
                    first_name:
                        document
                            .getElementById("accountFirstName")
                            ?.value.trim() || "",
                    middle_name:
                        document
                            .getElementById("accountMiddleName")
                            ?.value.trim() || "",
                    last_name:
                        document
                            .getElementById("accountLastName")
                            ?.value.trim() || "",
                    email:
                        document.getElementById("accountEmail")?.value.trim() ||
                        "",
                    role: document.getElementById("accountRole")?.value || "",
                    department:
                        document
                            .getElementById("accountDepartment")
                            ?.value.trim() || "",
                    job_title:
                        document
                            .getElementById("accountJobTitle")
                            ?.value.trim() || "",
                    password: password,
                    password_confirmation: passwordConfirmation,
                }),
            });
            const data = await response.json();
            if (response.status === 422) {
                const firstError = data?.errors
                    ? Object.values(data.errors).flat()[0]
                    : null;
                window.showToast?.(
                    firstError ||
                        data?.message ||
                        "Please check the account information.",
                    "error",
                );
                return;
            }
            if (!response.ok) {
                throw new Error(data?.message || "Failed to create account.");
            }
            window.showToast?.(
                data?.message || "User account created successfully.",
                "success",
            );
            await refreshAccountDirectory();
            form.reset();
        } catch (error) {
            console.error("CREATE ACCOUNT ERROR:", error);
            window.showToast?.(
                error?.message || "Failed to create account.",
                "error",
            );
        } finally {
            form.dataset.submitting = "false";
            if (submitButton) {
                submitButton.disabled = false;
                submitButton.innerHTML = `
                    <i class="ph ph-user-plus" aria-hidden="true"></i>
                        Create Account
                    `;
            }
        }
    });
}

document.addEventListener("DOMContentLoaded", initAccountManagementModal);

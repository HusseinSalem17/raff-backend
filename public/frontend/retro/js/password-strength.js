/**
 * Password strength indicator – shared by register, forgot password (reset), and any page that includes
 * #password-strength-indicator and #password. Updates rule-length, rule-number, rule-uppercase, rule-special on input.
 * Min length matches backend (8 characters). Requires jQuery.
 */
(function() {
    "use strict";

    var MIN_LENGTH = 8;

    function checkPasswordStrength() {
        var pwd = $("#password").val() || "";
        var hasMinLength = pwd.length >= MIN_LENGTH;
        var hasNumber = /\d/.test(pwd);
        var hasUppercase = /[A-Z]/.test(pwd);
        var hasSpecial = /[!@#$%^&*()_+\-=\[\]{};':"\\|,.<>\/?]/.test(pwd);
        if ($("#rule-length").length) {
            $("#rule-length").toggleClass("fulfilled", hasMinLength);
        }
        $("#rule-number").toggleClass("fulfilled", hasNumber);
        $("#rule-uppercase").toggleClass("fulfilled", hasUppercase);
        $("#rule-special").toggleClass("fulfilled", hasSpecial);
    }

    function init() {
        if (!$("#password-strength-indicator").length || !$("#password").length) {
            return;
        }
        $("#password").on("input", checkPasswordStrength);
        checkPasswordStrength();
    }

    if (typeof $ !== "undefined" && $.fn && $.fn.jquery) {
        $(document).ready(init);
    } else {
        document.addEventListener("DOMContentLoaded", function() {
            if (typeof $ !== "undefined") {
                $(document).ready(init);
            }
        });
    }
})();

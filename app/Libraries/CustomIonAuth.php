<?php

namespace App\Libraries;

use IonAuth\Libraries\IonAuth;

/**
 * Custom IonAuth Library
 * 
 * Extended version of IonAuth that uses our CustomIonAuthModel
 * to support loginType filtering during authentication.
 * 
 * This ensures proper provider authentication when multiple providers
 * share the same phone number but have different loginType values.
 */
// The currently supported IonAuth versions expose different declared properties.
#[\AllowDynamicProperties]
class CustomIonAuth extends IonAuth
{
    /**
     * Constructor
     * 
     * Overrides the parent constructor to use our CustomIonAuthModel
     * instead of the default IonAuthModel.
     */
    public function __construct()
    {
        // Check compatibility first
        $this->checkCompatibility();

        // Load config
        $this->config = config('IonAuth');

        // Initialize email service
        $this->email = \Config\Services::email();
        helper('cookie');

        // Initialize session
        $this->session = session();

        // CUSTOM: Use our extended model that supports loginType filtering
        $this->ionAuthModel = new \App\Models\CustomIonAuthModel();

        // Configure email if needed
        $emailConfig = $this->config->emailConfig;

        if ($this->config->useCiEmail && isset($emailConfig) && is_array($emailConfig)) {
            $this->email->initialize($emailConfig);
        }

        // Trigger initialization events
        $this->ionAuthModel->triggerEvents('library_constructor');
    }
}

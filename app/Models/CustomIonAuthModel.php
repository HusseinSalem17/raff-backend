<?php

namespace App\Models;

use IonAuth\Models\IonAuthModel;

/**
 * Custom IonAuth Model
 * 
 * Extended version of IonAuthModel to support loginType filtering.
 * This ensures that when multiple providers share the same phone number
 * but have different loginType values (email vs phone), the correct
 * provider is authenticated based on their registration method.
 */
class CustomIonAuthModel extends IonAuthModel
{
    /**
     * Login with loginType support
     * 
     * Extended login method that accepts an additional loginType parameter
     * to distinguish between users with the same phone but different login methods.
     * 
     * @param string      $identity    Phone number or email to login with
     * @param string      $password    Password
     * @param bool        $remember    Whether to remember the user
     * @param string|null $country_code Country code for phone-based login
     * @param string|null $loginType   Login type: 'phone' or 'email'
     * @return object|bool User object on success, false on failure
     */
    public function login(string $identity, string $password, bool $remember = false, $country_code = null, $loginType = null)
    {
        $this->triggerEvents('pre_login');

        // Validate basic inputs
        if (empty($identity) || empty($password)) {
            $this->setError('IonAuth.login_unsuccessful');
            return false;
        }

        $this->triggerEvents('extra_where');

        // Build the query based on whether country_code is provided
        $user = null;
        
        if (!empty($country_code)) {
            // When country_code is provided, first try to find an ADMIN user
            // Admin login should ALWAYS work regardless of loginType value in database
            // This ensures admins can login even if their loginType field is accidentally set
            $adminQuery = $this->db->table($this->tables['users'])
                ->select($this->identityColumn . ', users.email, users.id, users.password, users.active, users.last_login, users_groups.group_id')
                ->where($this->identityColumn, $identity)
                ->where('country_code', $country_code)
                ->join('users_groups', 'users.id = users_groups.user_id', 'left')
                ->where('users_groups.group_id', 1) // Admin only - no loginType filter for admins
                ->limit(1)
                ->orderBy('users.id', 'desc')
                ->get();
            
            $user = $adminQuery->getRow();
            
            // If no admin found, try to find a PARTNER user with loginType filter
            // Partners use loginType to distinguish between phone and email registered accounts
            if (!$user) {
                $partnerQuery = $this->db->table($this->tables['users'])
                    ->select($this->identityColumn . ', users.email, users.id, users.password, users.active, users.last_login, users_groups.group_id')
                    ->where($this->identityColumn, $identity)
                    ->where('country_code', $country_code)
                    ->join('users_groups', 'users.id = users_groups.user_id', 'left')
                    ->where('users_groups.group_id', 3); // Partner only
                
                // Apply loginType filter ONLY for partners (to distinguish between providers with same phone)
                if (!empty($loginType)) {
                    $partnerQuery = $partnerQuery->where('users.loginType', $loginType);
                }
                
                $partnerQuery = $partnerQuery->limit(1)
                    ->orderBy('users.id', 'desc')
                    ->get();
                
                $user = $partnerQuery->getRow();
            }
        } else {
            // Admin login without country code
            // No loginType filter for admin - admin should always be able to login
            $query = $this->db->table($this->tables['users'])
                ->select($this->identityColumn . ', users.email, users.id, users.password, users.active, users.last_login, users_groups.group_id')
                ->where($this->identityColumn, $identity)
                ->join('users_groups', 'users.id = users_groups.user_id', 'left')
                ->where('users_groups.group_id', 1) // Admin only when no country_code
                ->orderBy('users.id', 'desc')
                ->get();
            
            $user = $query->getRow();
        }

        // DEBUG: Log what user was found by CustomIonAuthModel
        if (isset($user)) {
            log_message('debug', '[CustomIonAuthModel] Found user ID: ' . $user->id . ' for identity: ' . $identity . ', loginType: ' . ($loginType ?? 'null'));
        } else {
            log_message('debug', '[CustomIonAuthModel] No user found for identity: ' . $identity . ', loginType: ' . ($loginType ?? 'null'));
        }

        if (isset($user)) {
            // Verify password
            if ($this->verifyPassword($password, $user->password, $identity)) {

                // Check if user is active
                if ($user->active == 0) {
                    $this->triggerEvents('post_login_unsuccessful');
                    $this->setError('IonAuth.login_unsuccessful_not_active');
                    return false;
                }

                // DEBUG: Log before setting session
                log_message('debug', '[CustomIonAuthModel] Setting session for user ID: ' . $user->id);

                // Set session and update login records
                $this->setSession($user);
                $this->updateLastLogin($user->id);
                $this->clearLoginAttempts($identity);
                $this->clearForgottenPasswordCode($identity);

                // Handle remember me functionality
                if ($this->config->rememberUsers) {
                    if ($remember) {
                        $this->rememberUser($identity);
                    } else {
                        $this->clearRememberCode($identity);
                    }
                }

                // Rehash password if needed (for security)
                $this->rehashPasswordIfNeeded($user->password, $identity, $password, $user->id);

                // Regenerate session for security (prevent session fixation)
                $this->session->regenerate(false);

                $this->triggerEvents(['post_login', 'post_login_successful']);
                $this->setMessage('IonAuth.login_successful');

                return $user;
            }
        }

        // Login failed - increment attempts
        $this->increaseLoginAttempts($identity);
        $this->triggerEvents('post_login_unsuccessful');
        $this->setError('IonAuth.login_unsuccessful');

        return false;
    }
}

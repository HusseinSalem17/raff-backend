<?php
namespace App\Controllers\admin;

use ZipArchive;
class Updater extends Admin
{
    public function index()
    {
        $this->ensure_update_450_exists();
        $db      = \Config\Database::connect();
        if ($this->isLoggedIn && $this->userIsAdmin) {
            setPageInfo($this->data, labels('Updater', 'Updater') . ' | ' . labels('admin_panel', 'Admin Panel'), 'updater');
            $db      = \Config\Database::connect();
            $this->data['version'] = $db->table('updates')->select('*')->orderBy('id', 'DESC')->get(1)->getResult();
            return view('backend/admin/template', $this->data);
        } else {
            return redirect('admin/login');
        }
    }
    public function is_dir_empty($dir)
    {
        if (!is_readable($dir)) return NULL;
        return (count(scandir($dir)) == 2);
    }
    public function upload_update_file()
    {
        $security = \Config\Services::security();

        if ($this->isLoggedIn && $this->userIsAdmin) {
            if (defined('ALLOW_MODIFICATION') && ALLOW_MODIFICATION == 0) {
                $response['error'] = true;
                $response['message'] = labels(DEMO_MODE_ERROR, DEMO_MODE_ERROR);
                $response['csrfName'] = $security->getTokenName();
                $response['csrfHash'] = $security->getHash();
                return $this->response->setJSON($response);
            }
            $db      = \Config\Database::connect();
            $sql_file=FCPATH . "app/Database/" . 'database.sql';  
            $purchase_code = $this->request->getPost('purchase_code');
            $quiz_url = $_SERVER['HTTP_HOST'] . str_replace(basename($_SERVER['SCRIPT_NAME']), "", $_SERVER['SCRIPT_NAME']);
            $curl = curl_init();
            curl_setopt_array($curl, array(
                CURLOPT_URL => 'https://validator.wrteam.in/edemand_validator?purchase_code=' . $purchase_code . '&domain_url=' . $quiz_url,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
                CURLOPT_CUSTOMREQUEST => 'GET',
            ));
            $response = curl_exec($curl);
            $response = json_decode($response, 1);
            unset($curl);
            if ($response["error"] == false) {
                helper('filesystem');
                $db      = \Config\Database::connect();
                $migrate = \Config\Services::migrations();
                if (!empty($_FILES['update_file']['name'][0])) {
                    if (!file_exists(FCPATH . UPDATE_PATH)) {
                        mkdir(FCPATH . UPDATE_PATH, 0777, true);
                    }
                    $uploadData = $this->request->getFile('update_file.0');
                    $ext = trim(strtolower($uploadData->getClientExtension()));
                    if ($ext != "zip") {
                        $response = [
                            "error" => true,
                            "message" => labels('Please insert a valid zip file', 'Please insert a valid zip file') . ".",
                            'data' => [],
                            $response['csrfName'] = $security->getTokenName(),
                            $response['csrfHash'] = $security->getHash(),
                        ];
                        return $this->response->setJSON($response);
                        die();
                    }
                    if ($uploadData->move(FCPATH . UPDATE_PATH)) {
                        $filename = $uploadData->getName();
                        ## Extract the zip file ---- start
                        $zip = new ZipArchive();
                        $res = $zip->open(FCPATH . UPDATE_PATH . $filename);
                        if ($res === TRUE) {
                            // Unzip path
                            $extractpath = FCPATH . UPDATE_PATH;
                            // Extract file
                            $zip->extractTo($extractpath);
                            $zip->close();
                            unlink(FCPATH . UPDATE_PATH . $filename);
                            if (file_exists(UPDATE_PATH . "package.json") || file_exists(UPDATE_PATH . "plugin/package.json")) {
                                /* Plugin / Module installer script */
                                $sub_directory = (file_exists(UPDATE_PATH . "plugin/package.json")) ? "plugin/" : "";
                                if (file_exists(UPDATE_PATH . $sub_directory . "package.json")) {
                                    $package_data = file_get_contents(UPDATE_PATH . $sub_directory . "package.json");
                                    $package_data = json_decode($package_data, true);
                                    if (!empty($package_data)) {
                                        /* Folders Creation - check if folders.json is set if yes then create folders listed in that file */
                                        if (isset($package_data['folders']) && !empty($package_data['folders'])) {
                                            /* create folders in the destination as set in the file */
                                            if (file_exists(UPDATE_PATH . $sub_directory . $package_data['folders'])) {
                                                $lines_array = file_get_contents(UPDATE_PATH . $sub_directory . $package_data['folders']);
                                                if (!empty($lines_array)) {
                                                    $lines_array = json_decode($lines_array);
                                                    foreach ($lines_array as $key => $line) {
                                                        if (!is_dir($line) && !file_exists($line)) {
                                                            mkdir($line, 0777, true);
                                                        }
                                                    }
                                                }
                                            }
                                        }
                                        /* Files Copy - check if files.json is set if yes then copy the files listed in that file */
                                        if (isset($package_data['files']) && !empty($package_data['files'])) {
                                            /* copy files from source to destination as set in the file */
                                            if (file_exists(UPDATE_PATH . $sub_directory . $package_data['files'])) {
                                                $lines_array = file_get_contents(UPDATE_PATH . $sub_directory . $package_data['files']);
                                                if (!empty($lines_array)) {
                                                    $lines_array = json_decode($lines_array);
                                                    foreach ($lines_array as $key => $line) {
                                                        copy(UPDATE_PATH.$sub_directory . $key, $line);
                                                    }
                                                }
                                            }
                                        }
                                        /* ZIP Extraction - check if archives.json is set if yes then extract the files on destination as mentioned */
                                        if (isset($package_data['archives']) && !empty($package_data['archives'])) {
                                            /* extract the archives in the destination folder as set in the file */
                                            if (file_exists(UPDATE_PATH . $sub_directory . $package_data['archives'])) {
                                                $lines_array = file_get_contents(UPDATE_PATH . $sub_directory . $package_data['archives']);
                                                if (!empty($lines_array)) {
                                                    $lines_array = json_decode($lines_array);
                                                    $zip = new ZipArchive;
                                                    foreach ($lines_array as $source => $destination) {
                                                        $source = UPDATE_PATH . $sub_directory . $source;
                                                        $res = $zip->open($source);
                                                        if ($res === TRUE) {
                                                            $destination = $source = $destination;
                                                            $zip->extractTo($destination);
                                                            $zip->close();
                                                        }
                                                    }
                                                }
                                            }
                                        }
                                        if (is_dir(FCPATH . "\\app\\Database\\Migrations") && !$this->is_dir_empty(FCPATH . "\\app\\Database\\Migrations")) {
                                            try {
                                                if (file_exists($sql_file)) {
                                                    $lines = file($sql_file);
                                                    for ($i = 0; $i < count($lines); $i++) {
                                                          if (!empty($lines[$i])) {
                                                            $db->query($lines[$i]);
                                                            }
                                                    }
                                                }
                                                $migrate->latest();
                                                if (isset($package_data['manual_queries']) && $package_data['manual_queries']) {
                                                    if (isset($package_data['query_path']) && $package_data['query_path'] != "") {
                                                        $sql = file_get_contents(UPDATE_PATH . $sub_directory . $package_data['query_path']);
                                                        if ($sql != "") {
                                                            $db->query($sql);
                                                        }
                                                    }
                                                }
                                            } catch (\Throwable $e) {
                                                log_message('error', '[UPDATER] Database Migration Error: ' . $e->getMessage());
                                            }
                                        }
                                        delete_files(FCPATH . UPDATE_PATH, true);
                                        $response['error'] = false;
                                        $response['message'] = labels('Congratulations', 'Congratulations') . '! ' . labels('the', 'The') . $package_data['name'] . ' ' . labels('is installed successfully on your system', 'is installed successfully on your system') . '. ' . $package_data['message_on_success'];
                                        $response['csrfName'] = $security->getTokenName();
                                        $response['csrfHash'] = $security->getHash();
                                        return $this->response->setJSON($response);
                                    } else {
                                        $response['error'] = true;
                                        $response['message'] = labels('Invalid plugin installer file!. No package data found / missing package data', '') . '.';
                                        $response['csrfName'] = $security->getTokenName();
                                        $response['csrfHash'] = $security->getHash();
                                        delete_files(FCPATH . UPDATE_PATH, true);
                                        return $this->response->setJSON($response);
                                    }
                                } else {
                                    $response['error'] = true;
                                    $response['message'] = labels('Invalid plugin installer file!. It seems like you are using some invalid file', 'Invalid plugin installer file!. It seems like you are using some invalid file') . '.';
                                    $response['csrfName'] = $security->getTokenName();
                                    $response['csrfHash'] = $security->getHash();
                                    delete_files(FCPATH . UPDATE_PATH, true);
                                    return $this->response->setJSON($response);
                                }
                            } else if (file_exists(UPDATE_PATH . "folders.json") || file_exists(UPDATE_PATH . "update/folders.json")) {
                                /* System updater script starts here */
                                $system_info = get_system_update_info();
                                if (isset($system_info['is_updatable']) && $system_info['is_updatable'] == false) {
                                    if (isset($system_info['db_current_version']) && $system_info['db_current_version'] == $system_info['file_current_version']) {
                                        $response['error'] = true;
                                        $response['message'] = labels('Oops!. This version is already updated into your system. Try another one', 'Oops!. This version is already updated into your system. Try another one');
                                        $response['csrfName'] = $security->getTokenName();
                                        $response['csrfHash'] = $security->getHash();
                                        delete_files(FCPATH . UPDATE_PATH, true);
                                        return $this->response->setJSON($response);
                                    } else {
                                        if ($system_info['previous_error']) {
                                            $response['error'] = true;
                                            $response['message'] = labels('Please update the system in a row', 'Please update the system in a row') . '.';
                                            $response['csrfName'] = $security->getTokenName();
                                            $response['csrfHash'] = $security->getHash();
                                            delete_files(FCPATH . UPDATE_PATH, true);
                                            return $this->response->setJSON($response);
                                        }
                                        $response['error'] = true;
                                        $response['message'] = labels('It seems like you are trying to update the system using wrong file', 'It seems like you are trying to update the system using wrong file') . '.';
                                        $response['csrfName'] = $security->getTokenName();
                                        $response['csrfHash'] = $security->getHash();
                                        delete_files(FCPATH . UPDATE_PATH, true);
                                        return $this->response->setJSON($response);
                                    }
                                }
                                /**check if  folder.json is set if yes then create folders listed in there*/
                                $sub_directory = (file_exists(UPDATE_PATH . "update/folders.json")) ? "update/" : "";
                                if (file_exists(UPDATE_PATH . $sub_directory . "folders.json")) {
                                    $lines_array = file_get_contents(UPDATE_PATH . $sub_directory . "folders.json");
                                    $lines_array = json_decode($lines_array);
                                    foreach ($lines_array as $key => $line) {
                                        if (!is_dir($line) && !file_exists($line)) {
                                            mkdir($line, 0777, true);
                                        }
                                    }
                                }
                                /**this will check if files.json is set if yes thn copy listed files in that file */
                                if (file_exists(UPDATE_PATH . $sub_directory . "files.json")) {
                                    $lines_array = file_get_contents(UPDATE_PATH . $sub_directory . "files.json");
                                    $lines_array = json_decode($lines_array);
                                    foreach ($lines_array as $key => $line) {
                                        copy(UPDATE_PATH .$sub_directory . $key, $line);
                                    }
                                }
                                /* ZIP Extraction - check if archives.json is set if yes then extract the files on destination as mentioned */
                                if (file_exists(UPDATE_PATH . $sub_directory . "archives.json")) {
                                    /* extract the archives in the destination folder as set in the file */
                                    $lines_array = file_get_contents(UPDATE_PATH . $sub_directory . "archives.json"); // $archive might create probs
                                    if (!empty($lines_array)) {
                                        $lines_array = json_decode($lines_array);
                                        foreach ($lines_array as $source => $destination) {
                                            $source = UPDATE_PATH . $sub_directory . $source;
                                            $res = $zip->open($source);
                                            if ($res === TRUE) {
                                                $zip->extractTo($destination);
                                                $zip->close();
                                            }
                                        }
                                    }
                                }
                                $data = array('version' => $system_info['file_current_version']);
                                $data = escape_array($data);
                                $builder = $db->table('updates')->insert($data);
                                if (!$this->is_dir_empty(FCPATH . "\\app\\Database\\Migrations")) {
                                    try {
                                        if (file_exists($sql_file)) {
                                                    $lines = file($sql_file);
                                                    for ($i = 0; $i < count($lines); $i++) {
                                                          if (!empty($lines[$i])) {
                                                            $db->query($lines[$i]);
                                                            }
                                                    }
                                                 }
                                        $migrate->latest();
                                        if (isset($system_info["query"]) && $system_info["query"]) {
                                            if ($system_info['query_path'] != '') {
                                                $sql = file_get_contents(UPDATE_PATH . $sub_directory . $system_info['query_path']);
                                                if ($sql != "") {
                                                    $db->query($sql);
                                                }
                                            }
                                        }
                                    } catch (\Throwable $e) {
                                    }
                                }
                                delete_files(FCPATH . UPDATE_PATH, true);
                                $response['error'] = false;
                                $response['purchase_code'] = $purchase_code;
                                $response['message'] = labels('Congratulations! The system is updated From  version', 'Congratulations! The system is updated From  version') . ' ' . $system_info['db_current_version'] . ' ' . labels('to', 'to') . ' '. $system_info['file_current_version'] . ' ' . labels('version successfully', 'version successfully');
                            } else {
                                $response['error'] = true;
                                $response['message'] = labels('Invalid update file!. It seems like you are trying to update the system using wrong file', 'Invalid update file!. It seems like you are trying to update the system using wrong file') . '.';
                                delete_files(FCPATH . UPDATE_PATH, true);
                            }
                        } else {
                            $response['error'] = true;
                            $response['message'] = labels('Extraction failed', 'Extraction failed');
                        }
                    } else {
                        $response['error'] = true;
                        // This error message may be variable. Update the translation later on when you have enough info
                        $response['message'] = $uploadData->getErrorString();
                    }
                } else {
                    $response['error'] = true;
                    $response['message'] = labels('You did not select a file to upload', 'You did not select a file to upload');
                }
                $response['csrfName'] = $security->getTokenName();
                $response['csrfHash'] = $security->getHash();
                return $this->response->setJSON($response);
            } else {
                $response['error'] = true;
                $response['message'] = labels('Purchase Code is Invalid', 'Purchase Code is Invalid');
                delete_files(FCPATH . UPDATE_PATH, true);
                return $this->response->setJSON($response);
            }
        } else {
            redirect('admin/login', 'refresh');
        }
    }

    private function ensure_update_450_exists()
    {
        $db = \Config\Database::connect();

        // Get latest version from DB
        $latest = $db->table('updates')
            ->select('version')
            ->orderBy('id', 'DESC')
            ->limit(1)
            ->get()
            ->getRow();

        // If nothing exists yet, or version is already >= 4.5.0 → do nothing
        if ($latest && version_compare($latest->version, '4.5.0', '>=')) {
            return;
        }

        // Check explicitly if 4.5.0 already exists (extra safety)
        $exists = $db->table('updates')
            ->where('version', '4.5.0')
            ->countAllResults();

        if ($exists == 0) {
            $db->table('updates')->insert([
                'version' => '4.5.0',
                'created_at' => date('Y-m-d H:i:s'),
            ]);
        }
    }
}

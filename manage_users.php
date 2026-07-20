<?php
$admin_pass = 'password'; // CHANGE THIS!
if (!isset($_SERVER['PHP_AUTH_PW']) || $_SERVER['PHP_AUTH_PW'] !== $admin_pass) {
    header('WWW-Authenticate: Basic realm="Restricted"');
    header('HTTP/1.0 401 Unauthorized');
    die('Unauthorized');
}

$file = 'users.json';
$users = json_decode(file_get_contents($file), true) ?? [];
$message = "";

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    copy($file, $file . '.bak'); 

    if (isset($_POST['delete'])) {
        $target = $_POST['original_username'];
        if (isset($users[$target])) {
            unset($users[$target]);
            file_put_contents($file, json_encode($users, JSON_PRETTY_PRINT));
            header("Location: " . $_SERVER['PHP_SELF']);
            exit;
        }
    } else {
        $orig = $_POST['original_username'];
        $new = $_POST['username'];
        
        // Remove old entry if renaming
        if ($orig !== '' && $orig !== $new && isset($users[$orig])) {
            unset($users[$orig]);
        }
        
        // Save new entry
        $users[$new] = [
            "nickname" => $_POST['nickname'],
            "is_testing_override" => ($_POST['test'] === '1' ? true : ($_POST['test'] === '0' ? false : null)),
            "real_webhook" => $_POST['real_webhook'],
            "test_webhook" => $_POST['test_webhook'],
            "image_style" => $_POST['image_style'], 
            "notifications_enabled" => ($_POST['notifications'] === 'true'),
            "push_app" => $_POST['push_app'],
            "push_webhook_url" => $_POST['push_webhook_url'],
            "hide_fields" => $_POST['hide_fields'] ?? [],
            "state_file" => "state/" . $new . "_state.json"
        ];
        
        file_put_contents($file, json_encode($users, JSON_PRETTY_PRINT));
        // Redirect to new username to update the form fields
        header("Location: " . $_SERVER['PHP_SELF'] . "?user=" . urlencode($new) . "&msg=saved");
        exit;
    }
}

// Check for success message in URL
if (isset($_GET['msg']) && $_GET['msg'] === 'saved') {
    $message = "User saved successfully.";
}

$selected = $_GET['user'] ?? '';
$data = $users[$selected] ?? null;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <style>
        body { font-family: sans-serif; padding: 15px; }
        .msg { padding: 10px; border-radius: 6px; margin-bottom: 15px; background: #d4edda; color: #155724; border: 1px solid #c3e6cb; }
        form { display: flex; flex-direction: column; gap: 10px; max-width: 400px; }
        input, select, button { padding: 12px; font-size: 16px; border-radius: 6px; border: 1px solid #ccc; }
        button { background: #007bff; color: white; border: none; cursor: pointer; }
        .nav { margin-bottom: 20px; }
        .nav a { margin-right: 10px; text-decoration: none; color: #007bff; }
    </style>
</head>
<body>
    <?php if ($message): ?><div class="msg"><?= htmlspecialchars($message) ?></div><?php endif; ?>

    <div class="nav">
        <?php foreach ($users as $u => $c): ?>
            <a href="?user=<?= urlencode($u) ?>"><?= $u ?></a>
        <?php endforeach; ?>
        <a href="?">Clear Form</a>
    </div>

    <h2>Add/Update User</h2>
    <form method="POST">
        <input type="hidden" name="original_username" value="<?= htmlspecialchars($selected) ?>">
        <input type="text" name="username" value="<?= htmlspecialchars($selected) ?>" placeholder="ABS Username" required>
        <input type="text" name="nickname" value="<?= htmlspecialchars($data['nickname'] ?? '') ?>" placeholder="Discord Nickname">
        <input type="text" name="real_webhook" value="<?= htmlspecialchars($data['real_webhook'] ?? '') ?>" placeholder="Real Discord Webhook">
        <input type="text" name="test_webhook" value="<?= htmlspecialchars($data['test_webhook'] ?? '') ?>" placeholder="Test Discord Webhook">
        <select name="test">
            <option value="">Discord Testmode - Global Default</option> 
            <option value="1" <?= ($data['is_testing_override'] === true) ? 'selected' : '' ?>>User Discord Testmode On</option>
            <option value="0" <?= ($data['is_testing_override'] === false) ? 'selected' : '' ?>>User Discord Testmode Off</option>
        </select>
        <select name="image_style">
    <option value="thumbnail" 
    <?= ($data['image_style'] ?? '') === 'thumbnail' ? 'selected' : '' ?>
    >Style: Thumbnail</option>
    <option value="image" 
    <?= ($data['image_style'] ?? '') === 'image' ? 'selected' : '' ?>
    >Style: Full Image</option>
</select>
<label style="font-weight: bold; margin-top: 10px;">Fields to Hide (Personal Discord):</label>
<div style="display: flex; flex-direction: column; gap: 5px;">
    <?php
    $fields = ['Author', 'Narrator', 'Series', 'Listening Time'];
    $hidden = $data['hide_fields'] ?? [];
    foreach ($fields as $field): ?>
        <label>
            <input type="checkbox" name="hide_fields[]" value="<?= $field ?>" 
            <?= in_array($field, $hidden) ? 'checked' : '' ?>> <?= $field ?>
        </label>
    <?php endforeach; ?>
</div>
        <select name="notifications">
            <option value="false" <?= ($data['notifications_enabled'] === false) ? 'selected' : '' ?>>Mobile Notifications Off</option>
            <option value="true" <?= ($data['notifications_enabled'] === true) ? 'selected' : '' ?>>Mobile Notifications On</option>
        </select>
        <select name="push_app">
            <option value="pushcut" <?= ($data['push_app'] ?? '') == 'pushcut' ? 'selected' : '' ?>>Pushcut App</option>
            <option value="ntfy" <?= ($data['push_app'] ?? '') == 'ntfy' ? 'selected' : '' ?>>NTFY App</option>
        </select>
        <input type="text" name="push_webhook_url" value="<?= htmlspecialchars($data['push_webhook_url'] ?? '') ?>" placeholder="Push URL">
        <button type="submit">Save User</button>
        <?php if ($selected): ?>
            <button type="submit" name="delete" style="background:#dc3545;" 
                onclick="return prompt('Enter Admin Password to confirm deletion:') === '<?= $admin_pass ?>'">
                Delete Entry
            </button>
        <?php endif; ?>
    </form>
</body>
</html>

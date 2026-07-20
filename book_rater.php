<?php
// book_rater.php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/notify_helper.php';


// Determine which user's dashboard to show
$selected_user = $_GET['user'] ?? 'c0ld'; // Default to your own key

// Validate user exists in config
if (!isset($users_config[$selected_user])) {
    die("User not found.");
}

$state_file = $users_config[$selected_user]['state_file'];
$state = file_exists($state_file) ? json_decode(file_get_contents($state_file), true) : [];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Rate Your Books</title>
    <style>
        body { font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; padding: 20px; background: #f4f4f9; color: #333; }
        nav { margin-bottom: 20px; padding: 10px; background: #fff; border-radius: 8px; box-shadow: 0 2px 4px rgba(0,0,0,0.1); }
        nav a { margin-right: 15px; text-decoration: none; color: #007bff; font-weight: bold; }
        .book-card { background: white; padding: 15px; border-radius: 12px; margin-bottom: 15px; box-shadow: 0 2px 8px rgba(0,0,0,0.1); display: flex; align-items: center; gap: 15px; }
        img { border-radius: 8px; width: 80px; height: auto; }
        .info { flex-grow: 1; }
        h3 { margin: 0 0 10px 0; font-size: 16px; }
        select, button { padding: 8px; border-radius: 6px; border: 1px solid #ccc; font-size: 14px; }
        button { background: #007bff; color: white; border: none; cursor: pointer; }
    </style>
</head>
<body>

<nav>
    <strong>Switch User:</strong> 
    <?php foreach ($users_config as $username => $cfg): ?>
        <a href="?user=<?php echo $username; ?>"><?php echo $username; ?></a>
    <?php endforeach; ?>
</nav>

<h2>Pending Ratings for <?php echo ucfirst($selected_user); ?></h2>

<?php
$found = false;
foreach ($state as $book_id => $data) {
    if (isset($data['status']) && $data['status'] === 'waiting_for_rating') {
        $found = true;
        $title = $data['title'] ?? "Unknown Book";
        $cover = $web_base_url . "/images/cover_" . $book_id . ".jpg";
?>
        <div class="book-card">
            <img src="<?php echo $cover; ?>" alt="Cover">
            <div class="info">
                <h3><?php echo htmlspecialchars($title); ?></h3>
                <form class="rating-form" onsubmit="submitRating(event)">
                    <input type="hidden" name="book_id" value="<?php echo $book_id; ?>">
                    <input type="hidden" name="user" value="<?php echo $selected_user; ?>">
                    <select name="rating">
                        <?php for ($i = 1; $i <= 11; $i++): ?>
                            <option value="<?php echo $i; ?>"><?php echo $i . ($i == 11 ? " 🏆" : " Stars"); ?></option>
                        <?php endfor; ?>
                    </select>
                    <button type="submit">Submit</button>
                </form>
                <div class="message" style="display:none; color: green; font-weight: bold;"></div>
            </div>
        </div>
<?php
    }
}

if (!$found) echo "<p>No pending ratings found for this user!</p>";
?>
</body>
</html>

<script>
function submitRating(event) {
    event.preventDefault();
    const form = event.target;
    const formData = new URLSearchParams(new FormData(form));

    fetch('rating_receiver.php?' + formData.toString())
        .then(response => response.text())
        .then(data => {
            if (data.trim() === "success") {
                form.style.display = 'none';
                const msg = form.nextElementSibling;
                msg.innerText = "✓ Rated successfully!";
                msg.style.display = 'block';
            } else {
                alert("Something went wrong: " + data);
            }
        })
        .catch(error => alert("Network error!"));
}
</script>

<?php
// --- CONFIGURATION ---
$botToken = "8152746761:AAEOzNxzc1gp9KTaczelrmGgeuveTksdoGc";
$adminID  = "6518289334"; // Get from @userinfobot
$binanceUID = "123456789";
$bnbAddress = "0xYourBNBAddress";

// --- DATABASE (Use Render's Internal Database or your cPanel DB) ---
$db_host = "your_cpanel_ip"; 
$db_user = "your_db_user";
$db_pass = "your_db_pass";
$db_name = "your_db_name";

$conn = new mysqli($db_host, $db_user, $db_pass, $db_name);

// --- HELPER FUNCTION ---
function bot($method, $params = []) {
    global $botToken;
    $ch = curl_init("https://api.telegram.org/bot$botToken/$method");
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, $params);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
    return json_decode(curl_exec($ch), true);
}

// --- RECEIVE UPDATES ---
$update = json_decode(file_get_contents("php://input"), true);
$msg = $update['message'] ?? null;
$cb  = $update['callback_query'] ?? null;
$chat_id = $msg['chat']['id'] ?? $cb['message']['chat']['id'] ?? null;

if (!$chat_id) exit;

$text = $msg['text'] ?? null;
$data = $cb['data'] ?? null;

// Register User
$conn->query("INSERT IGNORE INTO users (chat_id, balance, state) VALUES ('$chat_id', 0, 'idle')");
$user = $conn->query("SELECT * FROM users WHERE chat_id = '$chat_id'")->fetch_assoc();

// --- LOGIC ---

// 1. ADMIN PANEL (/admin)
if ($chat_id == $adminID && ($text == "/admin" || $data == "adm_main")) {
    $txt = "🛠 *MODERN ADMIN PANEL*\nManage your store settings below:";
    $kb = [
        [['text' => "➕ Add Product", 'callback_data' => "adm_add"], ['text' => "📦 My Products", 'callback_data' => "adm_list"]],
        [['text' => "👤 User Search", 'callback_data' => "adm_users"], ['text' => "💰 Deposits", 'callback_data' => "adm_deps"]]
    ];
    $mk = json_encode(['inline_keyboard' => $kb]);
    if ($data) bot('editMessageText', ['chat_id'=>$chat_id, 'message_id'=>$cb['message']['message_id'], 'text'=>$txt, 'parse_mode'=>'Markdown', 'reply_markup'=>$mk]);
    else bot('sendMessage', ['chat_id'=>$chat_id, 'text'=>$txt, 'parse_mode'=>'Markdown', 'reply_markup'=>$mk]);
}

// 2. USER START
if ($text == "/start" || $data == "main") {
    $bal = number_format($user['balance'], 2);
    $txt = "🚀 *WELCOME TO QUICKBUYS*\n\n💰 Balance: `$$bal` \nSelect an option:";
    $kb = [
        [['text' => "🛒 Shop Products", 'callback_data' => "shop"]],
        [['text' => "💳 Deposit Money", 'callback_data' => "dep"], ['text' => "👨‍💻 Admin", 'url' => "https://t.me/YourUser"]]
    ];
    $mk = json_encode(['inline_keyboard' => $kb]);
    if ($data) bot('editMessageText', ['chat_id'=>$chat_id, 'message_id'=>$cb['message']['message_id'], 'text'=>$txt, 'parse_mode'=>'Markdown', 'reply_markup'=>$mk]);
    else bot('sendMessage', ['chat_id'=>$chat_id, 'text'=>$txt, 'parse_mode'=>'Markdown', 'reply_markup'=>$mk]);
}

// 3. DEPOSIT SYSTEM (Screenshot)
if ($data == "dep") {
    $conn->query("UPDATE users SET state = 'wait_ss' WHERE chat_id = '$chat_id'");
    $txt = "💳 *USDT DEPOSIT*\n\nBinance UID: `$binanceUID` \nBNB Addr: `$bnbAddress` \n\n📸 Send screenshot after payment.";
    bot('editMessageText', ['chat_id'=>$chat_id, 'message_id'=>$cb['message']['message_id'], 'text'=>$txt, 'parse_mode'=>'Markdown']);
}

if ($msg['photo'] && $user['state'] == 'wait_ss') {
    $fid = end($msg['photo'])['file_id'];
    $conn->query("UPDATE users SET state = 'idle' WHERE chat_id = '$chat_id'");
    bot('sendMessage', ['chat_id'=>$chat_id, 'text' => "✅ Sent! Admin will add balance."]);
    bot('sendPhoto', [
        'chat_id' => $adminID,
        'photo' => $fid,
        'caption' => "💰 *NEW DEPOSIT*\nUser: `$chat_id` \nClick to add balance:",
        'reply_markup' => json_encode(['inline_keyboard' => [[['text' => "✅ Add Balance", 'callback_data' => "adm_pay_$chat_id"]]]])
    ]);
}

// 4. ADMIN ADDING BALANCE
if (strpos($data, "adm_pay_") === 0) {
    $u_id = substr($data, 8);
    $conn->query("UPDATE users SET state = 'input_$u_id' WHERE chat_id = '$adminID'");
    bot('sendMessage', ['chat_id'=>$adminID, 'text' => "Enter amount to add for $u_id:"]);
}

if (strpos($user['state'], 'input_') === 0) {
    $u_id = str_replace('input_', '', $user['state']);
    $amt = (float)$text;
    $conn->query("UPDATE users SET balance = balance + $amt, state = 'idle' WHERE chat_id = '$u_id'");
    $conn->query("UPDATE users SET state = 'idle' WHERE chat_id = '$adminID'");
    bot('sendMessage', ['chat_id'=>$adminID, 'text' => "Added $$amt!"]);
    bot('sendMessage', ['chat_id'=>$u_id, 'text' => "💰 $$amt added to balance!"]);
}

// 5. SHOPPING
if ($data == "shop") {
    $res = $conn->query("SELECT * FROM products");
    $kb = [];
    while($row = $res->fetch_assoc()) {
        $kb[] = [['text' => $row['name']." - $".$row['price'], 'callback_data' => "buy_".$row['id']]];
    }
    bot('editMessageText', ['chat_id'=>$chat_id, 'message_id'=>$cb['message']['message_id'], 'text' => "🛒 *SELECT PRODUCT*", 'parse_mode'=>'Markdown', 'reply_markup'=>json_encode(['inline_keyboard'=>$kb])]);
}

if (strpos($data, "buy_") === 0) {
    $pid = substr($data, 4);
    $p = $conn->query("SELECT * FROM products WHERE id = '$pid'")->fetch_assoc();
    if ($user['balance'] >= $p['price']) {
        $conn->query("UPDATE users SET balance = balance - {$p['price']} WHERE chat_id = '$chat_id'");
        bot('sendMessage', ['chat_id'=>$chat_id, 'text' => "✅ *PURCHASED!*\n\nData:\n`{$p['data']}`", 'parse_mode'=>'Markdown']);
    } else {
        bot('answerCallbackQuery', ['callback_query_id'=>$cb['id'], 'text' => "❌ No balance!", 'show_alert' => true]);
    }
}
?>

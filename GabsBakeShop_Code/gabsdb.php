<?php
$servername = "localhost";
$username = "XiJinPing";   
$password = "FUBMk1qGFzgfeMnKbDGI";       
$dbname = "GabsDatabase";


$conn = new mysqli($servername, $username, $password, $dbname);


if ($conn->connect_error) {
    die("Connection failed: " . $conn->connect_error);
}
?>
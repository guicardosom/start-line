<?php

// A small SMTP server for OutboxSenderTest, because Mailpit accepts everyone. It talks to one
// client at a time, and what it does depends on the recipient:
//
//   refused@...  refuses the recipient with 550, and repeats the address as real servers do
//   dropped@...  closes the connection instead of answering
//   closing@...  answers 421, which announces that it closes the connection, and closes it
//   last@...     takes the email, then closes the connection
//   silent@...   takes the whole email, but never confirms it
//
// Takes a port, 0 for any. Prints "port <number>", then "connected" for each client and
// "accepted <recipient>" for each email.

$server = stream_socket_server('tcp://127.0.0.1:'.$argv[1]);
echo 'port '.substr(strrchr(stream_socket_get_name($server, false), ':'), 1)."\n";

while (true) {
    $client = stream_socket_accept($server, -1);
    echo "connected\n";
    fwrite($client, "220 test\r\n");
    $recipient = '';
    while (false !== $line = fgets($client)) {
        if (str_starts_with($line, 'RCPT')) {
            $recipient = substr(strstr($line, '>', true), \strlen('RCPT TO:<'));
            if (str_starts_with($recipient, 'dropped@')) {
                break;
            }
            if (str_starts_with($recipient, 'closing@')) {
                fwrite($client, "421 Closing, $recipient\r\n");
                break;
            }
            fwrite($client, str_starts_with($recipient, 'refused@') ? "550 No such user $recipient\r\n" : "250 OK\r\n");
        } elseif (str_starts_with($line, 'DATA')) {
            fwrite($client, "354 Go ahead\r\n");
            while (".\r\n" !== $line && false !== $line) {
                $line = fgets($client);
            }
            echo "accepted $recipient\n";
            if (!str_starts_with($recipient, 'silent@')) {
                fwrite($client, "250 OK\r\n");
            }
            if (str_starts_with($recipient, 'last@')) {
                break;
            }
        } elseif (str_starts_with($recipient, 'silent@')) {
            continue;
        } elseif (str_starts_with($line, 'QUIT')) {
            fwrite($client, "221 Bye\r\n");
            break;
        } else {
            fwrite($client, "250 OK\r\n");
        }
    }
    fclose($client);
}

<?php

// A small SMTP server for OutboxSenderTest, because Mailpit accepts everyone. It talks to one
// client at a time, and what it does depends on the recipient:
//
//   refused@...  refuses the recipient with 550 5.1.1: no such mailbox
//   moved@...    refuses the recipient with 551 5.1.6, in two lines
//   later@...    refuses the recipient with 452 4.2.2: the mailbox is full for now
//   denied@...   refuses the recipient with 550 5.7.1: we may not send to them
//   full@...     takes the recipient, and refuses the email after its content with 552 5.2.2
//   dropped@...  closes the connection instead of answering
//   closing@...  answers 421, which announces that it closes the connection, and closes it
//   last@...     takes the email, then closes the connection
//   silent@...   takes the whole email, but never confirms it
//
// The refusals repeat the address, as real servers do.
//
// Takes a port, 0 for any, and then how to greet each client in turn. The last one is repeated:
//
//   220     lets the client in, and is the default
//   sender  lets it in, then refuses every sender with 550 5.1.1
//   drop    lets it in, then closes the connection before its first email
//   other codes turn the client away
//
// Prints "port <number>", then "connected" for each client and
// "accepted <recipient>" for each email.

$server = stream_socket_server('tcp://127.0.0.1:'.$argv[1]);
echo 'port '.substr(strrchr(stream_socket_get_name($server, false), ':'), 1)."\n";

$greetings = \array_slice($argv, 2) ?: ['220'];

while (true) {
    $client = stream_socket_accept($server, -1);
    echo "connected\n";
    $greeting = \count($greetings) > 1 ? array_shift($greetings) : $greetings[0];
    fwrite($client, (\in_array($greeting, ['drop', 'sender'], true) ? '220' : $greeting)." test\r\n");
    if ('drop' === $greeting) {
        fgets($client); // EHLO
        fwrite($client, "250 OK\r\n");
    }
    if (!\in_array($greeting, ['220', 'sender'], true)) {
        fclose($client);
        continue;
    }
    $recipient = '';
    while (false !== $line = fgets($client)) {
        if ('sender' === $greeting && str_starts_with($line, 'MAIL')) {
            fwrite($client, "550 5.1.1 No such sender\r\n");
        } elseif (str_starts_with($line, 'RCPT')) {
            $recipient = substr(strstr($line, '>', true), \strlen('RCPT TO:<'));
            if (str_starts_with($recipient, 'dropped@')) {
                break;
            }
            if (str_starts_with($recipient, 'closing@')) {
                fwrite($client, "421 Closing, $recipient\r\n");
                break;
            }
            fwrite($client, match (true) {
                str_starts_with($recipient, 'refused@') => "550 5.1.1 <$recipient>: No such user\r\n",
                str_starts_with($recipient, 'moved@') => "551-5.1.6 <$recipient>: Moved\r\n551 5.1.6 No new address\r\n",
                str_starts_with($recipient, 'later@') => "452 4.2.2 <$recipient>: Mailbox full\r\n",
                str_starts_with($recipient, 'denied@') => "550 5.7.1 <$recipient>: Relaying denied\r\n",
                default => "250 OK\r\n",
            });
        } elseif (str_starts_with($line, 'DATA')) {
            fwrite($client, "354 Go ahead\r\n");
            while (".\r\n" !== $line && false !== $line) {
                $line = fgets($client);
            }
            if (str_starts_with($recipient, 'full@')) {
                fwrite($client, "552 5.2.2 <$recipient>: Mailbox full\r\n");
                continue;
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

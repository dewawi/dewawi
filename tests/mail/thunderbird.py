"""A second, ordinary mail client on the same mailbox: reads (sets \\Seen), marks as read or unread, deletes and expunges.

Input on stdin as JSON: {"port", "cafile", "user", "password", "actions": [["read"|"seen"|"unseen"|"delete", uid], ...]}.
Prints only the resulting UIDs; never the credentials or message content.
"""
import imaplib
import json
import ssl
import sys

request = json.load(sys.stdin)
context = ssl.create_default_context(cafile=request['cafile'])
client = imaplib.IMAP4_SSL('127.0.0.1', request['port'], ssl_context=context)
client.authenticate('PLAIN', lambda _: ('\0' + request['user'] + '\0' + request['password']).encode())
client.select('INBOX')
for action, uid in request['actions']:
    if action == 'read':
        client.uid('FETCH', str(uid), '(BODY[])')
    elif action in ('seen', 'unseen'):
        client.uid('STORE', str(uid), '+FLAGS' if action == 'seen' else '-FLAGS', '(\\Seen)')
    elif action == 'delete':
        client.uid('STORE', str(uid), '+FLAGS', '(\\Deleted)')
client.expunge()
status, data = client.uid('SEARCH', 'ALL')
client.logout()
print(json.dumps({'uids': [int(uid) for uid in data[0].split()]}))

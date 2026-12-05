<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>{{ $title }} – MoreOrderz</title>
<link rel="stylesheet" href="/app/design.css">
<style>.lg{max-width:760px;margin:6vh auto 8vh;padding:0 18px;line-height:1.6}.lg h1{font-size:26px;margin:0 0 4px}.lg h2{font-size:17px;margin:22px 0 6px}.lg .muted{color:var(--muted)}.lg li{margin:3px 0}</style></head>
<body><div class="lg"><h1>{{ $title }}</h1><div class="muted">MoreOrderz · last updated {{ $updated }}</div>
@if ($page === 'privacy')
<p>MoreOrderz is the private business tool of one company and its own team (staff, virtual assistants, partners). It is not offered to the public and it does not sell to consumers through WhatsApp.</p>
<h2>What we use WhatsApp for</h2>
<ul><li>Work messages to our own team members: task reminders, approvals, daily summaries.</li><li>Replies they send back to the MoreOrderz number (for example "DONE" on a task), which the tool reads and records.</li></ul>
<h2>What we keep</h2>
<ul><li>The team member's name and WhatsApp number, as entered by the company.</li><li>Each message sent and received, with its time and delivery state (sent, delivered, read), as a work log.</li><li>Nothing is sold, shared with advertisers or used for marketing.</li></ul>
<h2>Who can see it</h2>
<p>Only the company's owner and the people the owner gives access to inside the tool. Data is kept on the company's own server, encrypted backups included.</p>
<h2>How long</h2>
<p>Messages are kept as long as the person works with the company, or less when the owner removes them.</p>
<h2>Your choices</h2>
<p>A team member can stop WhatsApp messages at any time (My account › messages, or by writing STOP), and can ask for his data to be deleted – see <a href="/data-deletion">Data deletion</a>.</p>
<h2>Contact</h2>
<p>all@moreorderz.com</p>
@else
<p>To have your data removed from MoreOrderz (your WhatsApp number and the messages exchanged with the MoreOrderz number):</p>
<ol><li>Send an e-mail to <b>all@moreorderz.com</b> with the subject "Delete my data" and the WhatsApp number it is about, or write <b>DELETE MY DATA</b> to the MoreOrderz WhatsApp number.</li><li>The company's owner removes the number and the messages within 30 days and confirms by e-mail or WhatsApp.</li></ol>
<p>Records the company must keep by law (for example payments) are kept for the time the law asks, without the WhatsApp messages.</p>
@endif
</div></body></html>

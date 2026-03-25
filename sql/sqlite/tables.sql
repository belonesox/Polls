CREATE TABLE /*_*/poll_vote (
  poll_vote_id INTEGER PRIMARY KEY AUTOINCREMENT,
  poll_id TEXT NOT NULL,
  poll_user TEXT NOT NULL,
  poll_ip TEXT NOT NULL,
  poll_answer INTEGER NOT NULL,
  poll_date TEXT NOT NULL
);

CREATE INDEX /*i*/poll_id_user ON /*_*/poll_vote (poll_id, poll_user);
CREATE INDEX /*i*/poll_id_ip ON /*_*/poll_vote (poll_id, poll_ip);
CREATE INDEX /*i*/poll_id_answer ON /*_*/poll_vote (poll_id, poll_answer);
CREATE INDEX /*i*/poll_date ON /*_*/poll_vote (poll_date);

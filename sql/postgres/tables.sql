CREATE TABLE /*_*/poll_vote (
  poll_vote_id BIGSERIAL PRIMARY KEY,
  poll_id VARCHAR(32) NOT NULL,
  poll_user VARCHAR(255) NOT NULL,
  poll_ip VARCHAR(255) NOT NULL,
  poll_answer INTEGER NOT NULL,
  poll_date CHAR(14) NOT NULL
);

CREATE INDEX /*i*/poll_id_user ON /*_*/poll_vote (poll_id, poll_user);
CREATE INDEX /*i*/poll_id_ip ON /*_*/poll_vote (poll_id, poll_ip);
CREATE INDEX /*i*/poll_id_answer ON /*_*/poll_vote (poll_id, poll_answer);
CREATE INDEX /*i*/poll_date ON /*_*/poll_vote (poll_date);

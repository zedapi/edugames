"use strict";

const REJECTED_TTL_SECONDS = 30 * 24 * 60 * 60;

const KEYS = {
  game: (id) => "chess:v1:game:" + id,
  games: "chess:v1:games",
  results: "chess:v1:results",
  rejected: "chess:v1:results:rejected",
  arenaMembers: (id) => "chess:v1:arena:" + id + ":members",
};

async function exec(pipeline) {
  const replies = await pipeline.exec();
  for (const [error] of replies || []) {
    if (error) throw error;
  }
}

function createStore(redis, ttlSeconds) {
  return {
    ping: () => redis.ping(),

    async saveGame(record) {
      await exec(
        redis
          .multi()
          .set(KEYS.game(record.id), JSON.stringify(record), "EX", ttlSeconds)
          .sadd(KEYS.games, record.id),
      );
    },

    async finishGame(id, payload) {
      const pipeline = redis.multi();
      if (payload) pipeline.hset(KEYS.results, id, JSON.stringify(payload));
      pipeline.del(KEYS.game(id)).srem(KEYS.games, id);
      await exec(pipeline);
    },

    async loadGames() {
      const ids = await redis.smembers(KEYS.games);
      const records = [];
      for (const id of ids) {
        const raw = await redis.get(KEYS.game(id));
        if (!raw) {
          await redis.srem(KEYS.games, id);
          continue;
        }
        try {
          records.push(JSON.parse(raw));
        } catch (_) {
          await redis.srem(KEYS.games, id);
        }
      }
      return records;
    },

    async loadResults() {
      const all = await redis.hgetall(KEYS.results);
      const results = [];
      for (const id of Object.keys(all)) {
        try {
          results.push(JSON.parse(all[id]));
        } catch (_) {
          await redis.hdel(KEYS.results, id);
        }
      }
      return results;
    },

    async ackResult(id) {
      await redis.hdel(KEYS.results, id);
    },

    async rejectResult(id, payload, detail) {
      await exec(
        redis
          .multi()
          .hset(KEYS.rejected, id, JSON.stringify({ payload, detail }))
          .expire(KEYS.rejected, REJECTED_TTL_SECONDS)
          .hdel(KEYS.results, id),
      );
    },

    async addArenaMember(arenaId, uid) {
      await exec(redis.multi().sadd(KEYS.arenaMembers(arenaId), String(uid)).expire(KEYS.arenaMembers(arenaId), 172800));
    },

    async arenaMembers(arenaId) {
      const ids = await redis.smembers(KEYS.arenaMembers(arenaId));
      return ids.map(Number).filter((uid) => Number.isInteger(uid) && uid > 0);
    },
  };
}

module.exports = { createStore, KEYS };

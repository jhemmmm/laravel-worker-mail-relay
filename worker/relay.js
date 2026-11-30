import { connect } from 'cloudflare:sockets';
import { handle } from './handler.js';

export default { fetch: (request, env) => handle(request, env, connect) };

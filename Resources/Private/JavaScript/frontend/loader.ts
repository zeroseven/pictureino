import {ImageResponse} from './types'

export class Loader {
  public requestImage(url: string, signal: AbortSignal, reload = false): Promise<ImageResponse> {
    return fetch(url, {signal, cache: reload ? 'reload' : 'default'})
      .then(async response => {
        const data = await response.json()

        if (!response.ok) {
          if(data.error) {
            return Promise.reject(data.error)
          } else {
            return Promise.reject({
              error: {
                message: response.statusText,
                code: response.status,
              },
            })
          }
        }

        return data
      })
  }
}

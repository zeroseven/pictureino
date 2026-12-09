import {ElementSize, ImageResponse, SourceMap} from './types'
import {Observer} from './observer'
import {Loader} from './loader'

const script = document.getElementById('pictureino-js')

function isValidRootMargin(margin: string | null | undefined): string {
  // A simple regex to check for valid CSS margin values for IntersectionObserver.
  // This is not exhaustive but covers common cases. It checks for numbers
  // followed by 'px' or '%' units, or '0', allowing for up to four space-separated values.
  // Examples: "10px", "5%", "10px 20%", "0 0 10px 0", etc.
  const cssMarginRegex = /^(0|(-?\d*\.?\d+(px|%)))(\s+(0|(-?\d*\.?\d+(px|%)))){0,3}$/i

  if (!margin || !cssMarginRegex.test(margin.trim())) {
    console.warn(`Pictureino: Invalid data-rootmargin value "${margin}". Falling back to "0px".`)
    return '0px'
  }
  return margin.trim()
}

const rootMargin = isValidRootMargin(script?.getAttribute('data-rootmargin'))

const webpSupport= (() : Promise<boolean> => {
  return new Promise<boolean>(resolve => {
    const img = new Image()
    img.onload = (): void => resolve(img.width > 0 && img.height > 0)
    img.onerror = (): void => resolve(false)
    img.src = 'data:image/webp;base64,UklGRkoAAABXRUJQVlA4WAoAAAAQAAAAAAAAAAAAQUxQSAwAAAARBxAR/Q9ERP8DAABWUDggGAAAABQBAJ0BKgEAAQAAAP4AAA3AAP7mtQAAAA=='
  })
})()

class PictureinoWrap extends HTMLElement {
  private image!: HTMLImageElement
  private config!: string
  private observer!: Observer
  private loader!: Loader
  private sources!: SourceMap
  private size!: ElementSize
  private cache: { [key: string]: ImageResponse } = {}
  private abortController: AbortController | null = null
  private imageListeners: AbortController | null = null

  constructor() {
    super()

    this.handleResize = this.handleResize.bind(this)
  }

  private async getRequestUri(): Promise<string> {
    const webp = await webpSupport ? 'webp/' : ''
    const width = Math.round(this.size.width)
    const height = Math.round(this.size.height)
    const view = Math.round(window.innerWidth)
    const retina = window.devicePixelRatio > 1 ? 2 : 1

    return `/-/pictureino/img/${view}${retina}x${this.config}/${webp}${width}x${height}/`
  }

  private updateImage(imageResponse: ImageResponse): void {
    this.image.width = imageResponse.processed.width
    this.image.height = imageResponse.processed.height

    if (imageResponse.processed.img1x) {
      this.image.src = imageResponse.processed.img1x
    }

    if (imageResponse.processed.img2x) {
      this.image.src = imageResponse.processed.img2x
      this.image.srcset = imageResponse.processed.img2x + ' 2x'
    } else {
      this.image.removeAttribute('srcset')
    }
  }

  private updateSourceTag(view: number, imageResponse: ImageResponse): void {
    const source = this.sources[view]

    if (source) {
      source.width = imageResponse.processed.width
      source.height = imageResponse.processed.height

      if (imageResponse.processed.img1x) {
        source.srcset = imageResponse.processed.img1x
      }

      if (imageResponse.processed.img2x) {
        source.srcset = imageResponse.processed.img2x + ' 2x'
      }
    }
  }

  private getSourceKey(view: number): number {
    const views = Object.keys(this.sources).map(Number)

    if(views.length) {
      const lowerViews = views.filter(value => value <= view)

      return lowerViews.length ? Math.max(...lowerViews) : 0
    }

    return 0
  }

  private handleResize(size: ElementSize): void {
    this.size = size
    this.updateSource()
  }

  private updateSource(): void {
    // If the image is narrower than 50px or has no height, we can keep its fallback image.
    // The persistent ResizeObserver will still be active and will trigger a load if the element grows later.
    if (this.size.width <= 50 || this.size.height <= 0) {
      return
    }

    this.getRequestUri().then((uri: string) => {
      // Cancel the previous request, so it cannot replace the image of the current size
      this.abortController?.abort()
      this.abortController = new AbortController()

      const cached = this.cache[uri]
      cached ? this.showResult(uri, cached, this.abortController.signal) : this.requestImage(uri, this.abortController.signal)
    })
  }

  private finishLoading(): void {
    delete this.dataset.loading
  }

  private requestImage(uri: string, signal: AbortSignal, reload = false): void {
    this.loader.requestImage(uri, signal, reload).then((result: ImageResponse) => {
      this.cache[uri] = result // Store result in cache
      this.showResult(uri, result, signal, reload)
    }).catch(error => {
      if (error.name !== 'AbortError') {
        setTimeout(() => this.finishLoading(), 1000)
      }
    })
  }

  private showResult(uri: string, result: ImageResponse, signal: AbortSignal, reload = false): void {
    const sourceKey = this.getSourceKey(result.view)
    sourceKey ? this.updateSourceTag(sourceKey, result) : this.updateImage(result)

    // Only the latest result may react to load and error events of the image
    this.imageListeners?.abort()
    const listeners = this.imageListeners = new AbortController()

    this.image.addEventListener('load', () => {
      listeners.abort()
      this.finishLoading()
    }, {signal: listeners.signal})

    this.image.addEventListener('error', () => {
      listeners.abort()
      delete this.cache[uri]

      if (signal.aborted) {
        return
      }

      // The browser may have cached a response whose processed image has been removed since. Ask the server once more.
      reload ? this.finishLoading() : this.requestImage(uri, signal, true)
    }, {signal: listeners.signal})
  }

  private collectSources(): void {
    const picture = this.image.closest('picture') as HTMLPictureElement

    if (picture) {
      Array.from(picture.getElementsByTagName('source')).forEach((source: HTMLSourceElement) => {
        const mediaAttr = source.getAttribute('media')
        const matches = mediaAttr?.match(/\d+/)
        const view = matches ? parseInt(matches[0], 10) : null

        if (view) {
          this.sources[view] = source
        }
      })
    }
  }

  init(image: HTMLImageElement, config: string): void {
    this.image = image
    this.config = config
    this.observer = new Observer(this, rootMargin)
    this.loader = new Loader()
    this.sources = {}
    this.size = {
      width: image.offsetWidth,
      height: image.offsetHeight,
    }
    this.abortController = null

    this.dataset.loading = ''
    delete this.dataset.config

    this.collectSources()

    // When in view, set up the persistent resize observer
    this.observer.onResize(this.handleResize)
    this.observer.inView(isIntersecting => {
      if (isIntersecting) {
        this.observer.resume()
      } else {
        this.observer.pause()
      }
    })
  }

  connectedCallback(): void {
    const images: HTMLCollectionOf<HTMLImageElement>  = this.getElementsByTagName('img')
    const config: string = this.getAttribute('data-config') || ''

    if (config) {
      if (images.length === 0) {
        const observer = new MutationObserver((_mutations: MutationRecord[], o: MutationObserver) => {
          o.disconnect()
          this.connectedCallback()
        })

        observer.observe(this, {childList: true, subtree: true})
      } else {
        this.init(images[0], config)
      }
    } else {
      console.warn('PictureinoWrap: Missing "data-config" attribute.')
    }
  }

  disconnectedCallback(): void {
    if (this.observer) {
      this.observer.disconnect()
    }
    if (this.abortController) {
      this.abortController.abort()
    }
  }
}

customElements.define('pictureino-wrap', PictureinoWrap)

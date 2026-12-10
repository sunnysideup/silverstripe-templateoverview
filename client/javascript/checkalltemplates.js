const SmokeTester = {
  useJSTest: false,

  totalResponseTime: 0,

  numberOfTests: 0,

  numberOfTestsDone: 0,

  nextItemRetrieved: false,

  numberOfErrors: 0,

  list: Array.from(document.querySelectorAll('.checker-list .link-item')),

  baseURL: 'admin/templateoverviewsmoketestresponse/testone/',

  item: null,

  stop: true,

  liveCheckbox: document.getElementById('CompareLive'),

  liveDifferences: new Map(),

  livePagesCompared: 0,

  livePagesDifferent: 0,

  startButton: document.querySelector('.start'),

  init: function () {
    document.getElementById('NumberOfTests').textContent =
      SmokeTester.list.length
    if (SmokeTester.liveCheckbox) {
      SmokeTester.liveCheckbox.addEventListener('change', function () {
        document.body.classList.toggle('compare-live', this.checked)
      })
    }
    SmokeTester.startButton.addEventListener('click', function () {
      console.log('start')
      if (SmokeTester.stop === true) {
        this.textContent = 'Stop'
        SmokeTester.stop = false
        this.classList.add('stoppable')

        if (!SmokeTester.item) {
          SmokeTester.item = SmokeTester.list.shift()
        }

        if (SmokeTester.item) {
          console.log('check', SmokeTester.item)
          SmokeTester.checkURL()
        } else {
          SmokeTester.setComplete()
        }
      } else {
        this.textContent = 'Start'
        SmokeTester.stop = true
        this.classList.remove('stoppable')
      }
    })
  },

  getResponseColor: function (seconds) {
    const colorStops = [
      { r: 204, g: 255, b: 204 }, // Light green
      { r: 0, g: 100, b: 0 }, // Dark green
      { r: 173, g: 216, b: 230 }, // Light blue
      { r: 0, g: 0, b: 139 }, // Dark blue
      { r: 255, g: 255, b: 224 }, // Light yellow
      { r: 255, g: 215, b: 0 }, // Dark yellow
      { r: 255, g: 165, b: 0 }, // Orange
      { r: 255, g: 69, b: 0 }, // Red
      { r: 139, g: 0, b: 0 }, // Dark red
      { r: 0, g: 0, b: 0 } // Black
    ]

    function interpolateColor (start, end, factor) {
      const r = Math.round(start.r + factor * (end.r - start.r))
      const g = Math.round(start.g + factor * (end.g - start.g))
      const b = Math.round(start.b + factor * (end.b - start.b))
      return `rgb(${r},${g},${b})`
    }

    const numSteps = colorStops.length - 1
    const step = Math.floor((seconds / 10) * numSteps)
    const nextStep = step + 1
    const localT = Math.min(
      1,
      ((seconds % (10 / numSteps)) / (10 / numSteps)) * 1.5
    )

    return interpolateColor(colorStops[step], colorStops[nextStep], localT)
  },

  getContrastingColor: function (hexColor) {
    hexColor = hexColor.replace('#', '')

    const r = parseInt(hexColor.substring(0, 2), 16)
    const g = parseInt(hexColor.substring(2, 4), 16)
    const b = parseInt(hexColor.substring(4, 6), 16)

    const luminance = (0.299 * r + 0.587 * g + 0.114 * b) / 255

    return luminance > 0.5 ? '#000000' : '#FFFFFF'
  },

  baseLink: '',

  currentSortDirection: 'asc',

  currentSortSelection: '',

  sortTable: function (tdSelector, headerElement) {
    // Toggle sort direction
    if (SmokeTester.currentSortSelection === tdSelector) {
      SmokeTester.currentSortDirection =
        SmokeTester.currentSortDirection === 'asc' ? 'desc' : 'asc'
    } else {
      SmokeTester.currentSortDirection = 'asc'
      SmokeTester.currentSortSelection = tdSelector
    }

    const table = document.querySelector('table')
    const tbody = table.querySelector('tbody')
    const rows = Array.from(tbody.querySelectorAll('tr'))

    // Remove sort classes from all headers
    table
      .querySelectorAll('th')
      .forEach(th =>
        th.classList.remove('sort-asc', 'sort-desc', 'sort-active')
      )

    // Add sort classes to the clicked header element
    headerElement.classList.add('sort-active')
    headerElement.classList.add(
      SmokeTester.currentSortDirection === 'asc' ? 'sort-asc' : 'sort-desc'
    )

    // Sort rows
    rows.sort((rowA, rowB) => {
      const cellA = rowA.querySelector(tdSelector).textContent.trim()
      const cellB = rowB.querySelector(tdSelector).textContent.trim()

      const isNumber = !isNaN(cellA) && !isNaN(cellB)
      const valueA = isNumber ? parseFloat(cellA) : cellA.toLowerCase()
      const valueB = isNumber ? parseFloat(cellB) : cellB.toLowerCase()

      if (SmokeTester.currentSortDirection === 'asc') {
        return valueA > valueB ? 1 : -1
      } else {
        return valueA < valueB ? 1 : -1
      }
    })

    // Append sorted rows to tbody
    rows.forEach(row => tbody.appendChild(row))
  },

  checkURL: function () {
    console.log('checkURL function called')
    if (!SmokeTester.stop) {
      SmokeTester.nextItemRetrieved = false
      const linkItem = SmokeTester.item
      console.log('Link item:', linkItem)
      let data = {}
      if (SmokeTester.useJSTest) {
        SmokeTester.baseLink = SmokeTester.item.dataset.link
        console.log('Using JS test. Base link:', SmokeTester.baseLink)
      } else {
        SmokeTester.baseLink = SmokeTester.baseURL
        console.log('Using base URL:', SmokeTester.baseLink)
        const isCMSLink = linkItem.dataset.isCmsLink
        const testLink = linkItem.dataset.link
        data = {
          test: testLink,
          iscmslink: isCMSLink,
          unique: new Date().getTime(),
          ajax: 1
        }
        if (SmokeTester.shouldCompareLive(linkItem)) {
          data.comparelive = 1
        }
        console.log('Data object constructed:', data)
      }

      const rowID = linkItem.getAttribute('ID')
      const tableRow = document.getElementById(rowID)
      console.log('Row ID:', rowID, 'Table row:', tableRow)
      tableRow.classList.add('loading')
      fetch(`${SmokeTester.baseLink}?${new URLSearchParams(data)}`, {
        method: 'GET',
        timeout: 30000
      })
        .then(response => response.text())
        .then(data => {
          console.log('Fetch response received')
          let jsonData = null
          if (data.length > 1) {
            jsonData = JSON.parse(data)
            console.log('Parsed JSON data:', jsonData)

            if (jsonData.status !== 'success') {
              SmokeTester.numberOfErrors++
              console.log(
                'Error detected. Total errors:',
                SmokeTester.numberOfErrors
              )
            }
            tableRow.classList.remove('loading')
            tableRow.classList.add(jsonData.status)

            tableRow.querySelector('td.http-response').textContent =
              jsonData.httpResponse
            tableRow.querySelector('td.w3-check').textContent =
              jsonData.w3Content
            tableRow.querySelector('td.content').textContent = jsonData.content
            if (jsonData.liveCompare) {
              SmokeTester.addLiveResult(
                tableRow,
                linkItem.dataset.link,
                jsonData.liveCompare
              )
            }

            if (jsonData.responseTime) {
              const bgColour = SmokeTester.getResponseColor(
                jsonData.responseTime
              )
              const fontColour = SmokeTester.getContrastingColor(bgColour)
              SmokeTester.numberOfTestsDone++
              console.log(
                'Response time:',
                jsonData.responseTime,
                'Background color:',
                bgColour,
                'Font color:',
                fontColour
              )
              tableRow.querySelector('td.response-time').textContent =
                jsonData.responseTime
              tableRow.querySelector('td.response-time').style.backgroundColor =
                bgColour
              tableRow.querySelector('td.response-time').style.color =
                fontColour

              const errorRate =
                (
                  SmokeTester.numberOfErrors / SmokeTester.numberOfTestsDone
                ).toFixed(1) + '%'
              const responseTimeRounded = (
                SmokeTester.totalResponseTime / SmokeTester.numberOfTestsDone
              ).toFixed(2)
              SmokeTester.totalResponseTime += jsonData.responseTime

              console.log(
                'Updated metrics - Tests done:',
                SmokeTester.numberOfTestsDone,
                'Avg response time:',
                responseTimeRounded,
                'Error rate:',
                errorRate
              )

              document.getElementById('NumberOfTestsDone').textContent =
                SmokeTester.numberOfTestsDone
              document.getElementById('AverageResponseTime').textContent =
                responseTimeRounded
              document.getElementById('NumberOfErrors').textContent =
                SmokeTester.numberOfErrors
              document.getElementById('ErrorRate').textContent = errorRate
            }
          } else {
            SmokeTester.numberOfErrors++
            console.log(
              'Data length <= 1, marking as error. Total errors:',
              SmokeTester.numberOfErrors
            )
            tableRow.classList.remove('loading')
            tableRow.classList.add('error')
            tableRow.querySelector('td.content').innerHTML = 'Error'
          }
          SmokeTester.runNextItem()
        })
        .catch(error => {
          console.log('Fetch error:', error)

          tableRow.classList.remove('loading')
          tableRow.classList.add('error')
          tableRow.querySelector('td.content').innerHTML = 'Error: ' + error

          SmokeTester.runNextItem()
        })
    } else {
      console.log('checkURL stopped as SmokeTester.stop is true')
    }
  },

  /**
   * Only public front-end pages are compared with the live site, and only if the box is ticked.
   * @param {HTMLElement} linkItem table row
   * @returns {boolean}
   */
  shouldCompareLive: function (linkItem) {
    return (
      SmokeTester.liveCheckbox !== null &&
      SmokeTester.liveCheckbox.checked &&
      linkItem.dataset.isCmsLink !== '1'
    )
  },

  /**
   * Shows the result in the table row and adds the differences to the list that
   * lists every difference once, however many pages it is on.
   * @param {HTMLElement} tableRow
   * @param {string} link
   * @param {{status: string, summary: string, differences: Array}} result
   */
  addLiveResult: function (tableRow, link, result) {
    const cell = tableRow.querySelector('td.live-check')
    cell.textContent = result.summary
    cell.classList.add('live-' + result.status)
    if (result.status === 'error' || result.status === 'skipped') {
      return
    }
    SmokeTester.livePagesCompared++
    if (result.differences.length > 0) {
      SmokeTester.livePagesDifferent++
    }
    result.differences.forEach(difference => {
      if (!SmokeTester.liveDifferences.has(difference.key)) {
        difference.links = []
        SmokeTester.liveDifferences.set(difference.key, difference)
      }
      SmokeTester.liveDifferences.get(difference.key).links.push(link)
    })
    SmokeTester.renderLiveDifferences()
  },

  renderLiveDifferences: function () {
    document.getElementById('LiveDifferences').hidden = false
    document.getElementById('LiveDifferencesStats').textContent =
      SmokeTester.livePagesCompared +
      ' page(s) compared, ' +
      SmokeTester.livePagesDifferent +
      ' with differences, ' +
      SmokeTester.liveDifferences.size +
      ' different difference(s).'
    const sideLabels = { mysite: 'only on MYSITE: ', live: 'only on LIVE: ' }
    const rows = Array.from(SmokeTester.liveDifferences.values()).sort(
      (a, b) => b.links.length - a.links.length
    )
    const tbody = document.getElementById('LiveDifferencesList')
    tbody.textContent = ''
    rows.forEach(difference => {
      const tr = document.createElement('tr')
      const all =
        difference.links.length === SmokeTester.livePagesCompared &&
        difference.links.length > 1
      const cells = [
        all ? 'ALL (' + difference.links.length + ')' : difference.links.length,
        difference.group || difference.kind.toUpperCase(),
        (difference.source !== 'page' ? difference.source + ': ' : '') +
          (sideLabels[difference.side] || '') +
          difference.text,
        difference.links.slice(0, 3).join(', ')
      ]
      cells.forEach(text => {
        const td = document.createElement('td')
        td.textContent = text
        tr.appendChild(td)
      })
      tbody.appendChild(tr)
    })
  },

  setComplete: function () {
    const btn = SmokeTester.startButton
    btn.disabled = true
    btn.textContent = 'Complete'
    btn.classList.remove('stoppable')
    btn.classList.add('done')
  },

  runNextItem: function () {
    if (!SmokeTester.nextItemRetrieved) {
      SmokeTester.item = null
      SmokeTester.item = SmokeTester.list.shift()
      console.log('Next item in list:', SmokeTester.item)
      SmokeTester.nextItemRetrieved = true
    }
    if (SmokeTester.item) {
      console.log('Setting timeout for next checkURL call')
      setTimeout(() => {
        SmokeTester.checkURL()
      }, 10)
    } else {
      console.log('No more items. Process complete.')
      SmokeTester.setComplete()
    }
  }
}

document.addEventListener('DOMContentLoaded', () => {
  SmokeTester.init()
})
